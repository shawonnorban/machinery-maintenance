<?php

declare(strict_types=1);

namespace App\Modules\Mail\Http\Controllers\Api;

use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailHost;
use App\Modules\Mail\Resources\MailAccountResource;
use App\Modules\Mail\Resources\MailHostResource;
use App\Modules\Mail\Support\MailboxTester;
use App\Modules\Mail\Support\ServerProbe;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Mail → Setup (AnnotechERP 40, step 1), what the resource lists cannot do:
 * look at the server and approve its certificate, test an account's login,
 * and set many people's accounts at once (Norban has 300+).
 */
class MailSetupApiController extends ApiController
{
    /** The pick lists of the setup screens: the servers, and the company's people — each with the mail account they have, if any. */
    public function options(): JsonResponse
    {
        $this->allow('mail.accounts.manage');
        $company = $this->company();
        $held = MailAccount::query()->whereNotNull('user_id')->pluck('id', 'user_id');

        return ApiResponse::ok([
            'servers' => MailHost::query()->orderBy('name')->get(['id', 'name', 'auth_mode', 'active'])->all(),
            'users' => $this->people($company)->map(fn ($u): array => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'account_id' => $held->get($u->id)])->all(),
        ]);
    }

    /**
     * Looks at both ends without logging in: the certificate each shows, and
     * what SMTP offers after TLS. Keeps it on the server for the screen.
     */
    public function probe(string $id, ServerProbe $probe): JsonResponse
    {
        $this->allow('mail.accounts.manage');
        $host = MailHost::query()->findOrFail($id);
        $imap = $probe->incoming($host->imap_host, $host->imap_port, $host->imap_encryption, (string) $host->incoming_protocol);
        $smtp = $probe->smtp($host->smtp_host, $host->smtp_port, $host->smtp_encryption);

        $host->forceFill([
            'imap_certificate' => $imap['certificate'], 'smtp_certificate' => $smtp['certificate'],
            'smtp_capabilities' => $smtp['capabilities'] ?: $host->smtp_capabilities, 'smtp_size_limit' => $smtp['size'] ?? $host->smtp_size_limit,
            'probed_at' => now(),
        ])->save();

        return ApiResponse::ok([
            'server' => app(MailHostResource::class)->present($host->fresh()),
            'imap' => $imap,
            'smtp' => $smtp,
        ]);
    }

    /**
     * Approves the certificates the last probe saw, by their fingerprints. Only
     * what the server itself showed can be approved — never a typed value.
     */
    public function trust(Request $request, string $id): JsonResponse
    {
        $this->allow('mail.accounts.manage');
        $host = MailHost::query()->findOrFail($id);
        $data = $request->validate([
            'imap_fingerprint' => ['nullable', 'string', 'size:64'],
            'smtp_fingerprint' => ['nullable', 'string', 'size:64'],
        ]);
        $pins = [];
        foreach (['imap', 'smtp'] as $end) {
            $given = isset($data["{$end}_fingerprint"]) ? strtolower((string) $data["{$end}_fingerprint"]) : null;
            if ($given === null) {
                continue;
            }
            $seen = $host->getAttribute("{$end}_certificate")['fingerprint'] ?? null;
            if ($seen === null || ! hash_equals($seen, $given)) {
                throw ValidationException::withMessages(["{$end}_fingerprint" => __('mail.v.fingerprint_not_seen')]);
            }
            $pins["{$end}_fingerprint"] = $given;
        }
        if ($pins === []) {
            throw ValidationException::withMessages(['imap_fingerprint' => __('mail.v.fingerprint_not_seen')]);
        }
        $host->forceFill($pins + ['trusted_at' => now(), 'trusted_by' => $this->caller()->auditUserId()])->save();

        return ApiResponse::ok(app(MailHostResource::class)->present($host->fresh()));
    }

    /** Logs in to one mailbox through the master user and keeps the answer on it. */
    public function test(string $id, MailboxTester $tester): JsonResponse
    {
        $this->allow('mail.accounts.manage');
        $account = MailAccount::query()->with('host')->findOrFail($id);

        return ApiResponse::ok([
            'result' => $tester->test($account),
            'mailbox' => app(MailAccountResource::class)->present($account->fresh(['host', 'user'])),
        ]);
    }

    /**
     * Many accounts at once, pasted one per line: "mail address, person"
     * (comma, semicolon or tab, as from Excel). The person is named by their
     * ERP sign-in email, employee code or full name; left out, it is whoever
     * signs in with the mail address itself. One account a person: a line
     * whose person is not found, or has an account already, is listed back
     * with its reason, not stopped on.
     */
    public function bulk(Request $request): JsonResponse
    {
        $this->allow('mail.accounts.manage');
        $company = $this->company();
        $data = $request->validate([
            'mail_host_id' => ['required', 'string', Rule::exists('mail_hosts', 'id')->where('company_id', $company)],
            'lines' => ['required', 'string', 'max:200000'],
        ]);
        $host = MailHost::query()->findOrFail($data['mail_host_id']);
        if ($host->auth_mode !== 'MASTER') {
            throw ValidationException::withMessages(['mail_host_id' => __('mail.v.bulk_needs_master')]);
        }

        $accounts = MailAccount::query()->get(['email', 'user_id']);
        $existing = $accounts->pluck('email')->flip();
        $taken = $accounts->pluck('user_id')->filter()->flip();
        $people = $this->people($company);
        $key = fn (?string $v): string => mb_strtolower(trim((string) $v));
        $byEmail = $people->keyBy(fn ($u): string => $key($u->email));
        $byCode = $people->filter(fn ($u): bool => filled($u->employee_code))->keyBy(fn ($u): string => $key($u->employee_code));
        $byName = $people->groupBy(fn ($u): string => $key($u->name));
        $created = [];
        $skipped = [];
        $actor = $this->caller()->auditUserId();

        DB::transaction(function () use ($data, $host, $company, $existing, $taken, $byEmail, $byCode, $byName, $key, $actor, &$created, &$skipped): void {
            foreach (preg_split('/\R/u', $data['lines']) ?: [] as $n => $raw) {
                $raw = trim($raw);
                if ($raw === '') {
                    continue;
                }
                $parts = array_map('trim', preg_split('/[\t,;]/', $raw) ?: []);
                $email = strtolower($parts[0] ?? '');
                $who = $key(($parts[1] ?? '') ?: $email);
                $named = $byName->get($who);
                $person = $byEmail->get($who) ?? $byCode->get($who) ?? ($named?->count() === 1 ? $named->first() : null);
                $reason = match (true) {
                    filter_var($email, FILTER_VALIDATE_EMAIL) === false => 'NOT_AN_ADDRESS',
                    $existing->has($email) => 'ALREADY_THERE',
                    $person === null => $named !== null && $named->count() > 1 ? 'SAME_NAME' : 'NO_PERSON',
                    $taken->has($person->id) => 'HAS_ONE',
                    default => null,
                };
                if ($reason !== null) {
                    $skipped[] = ['line' => $n + 1, 'text' => $raw, 'reason' => $reason];

                    continue;
                }
                MailAccount::query()->create([
                    'company_id' => $company, 'user_id' => $person->id, 'mail_host_id' => $host->id, 'email' => $email, 'display_name' => $person->name,
                    'login' => strstr($email, '@', true) ?: $email, 'created_by' => $actor,
                ]);
                $existing->put($email, true);
                $taken->put($person->id, true);
                $created[] = ['email' => $email, 'person' => $person->name];
            }
        });

        return ApiResponse::ok(['created' => $created, 'skipped' => $skipped]);
    }

    /** @return Collection<int, object{id: string, name: string, email: string, employee_code: ?string}> the company's active people */
    private function people(string $company): Collection
    {
        return DB::table('users as u')->join('company_users as cu', 'cu.user_id', '=', 'u.id')
            ->where('cu.company_id', $company)->where('cu.status', 'ACTIVE')->where('u.status', 'ACTIVE')->whereNull('u.deleted_at')->orderBy('u.name')
            ->get(['u.id', 'u.name', 'u.email', 'u.employee_code'])->unique('id')->values();
    }

    private function company(): string
    {
        return app(TenantContext::class)->companyId();
    }
}
