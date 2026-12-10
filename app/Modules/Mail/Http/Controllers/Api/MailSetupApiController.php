<?php

declare(strict_types=1);

namespace App\Modules\Mail\Http\Controllers\Api;

use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailAccountUser;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Mail → Setup (AnnotechERP 40, step 1), what the resource lists cannot do:
 * look at the server and approve its certificate, test a mailbox's login,
 * give a mailbox to people, add many mailboxes at once (Norban has 300+), and
 * the caller's own mailboxes for the mail screen.
 */
class MailSetupApiController extends ApiController
{
    /** The pick lists of the setup screens: the servers and the company's people. */
    public function options(): JsonResponse
    {
        $this->allow('mail.accounts.manage');
        $company = $this->company();

        return ApiResponse::ok([
            'servers' => MailHost::query()->orderBy('name')->get(['id', 'name', 'auth_mode', 'active'])->all(),
            'users' => DB::table('users as u')->join('company_users as cu', 'cu.user_id', '=', 'u.id')
                ->where('cu.company_id', $company)->where('cu.status', 'ACTIVE')->where('u.status', 'ACTIVE')->orderBy('u.name')
                ->get(['u.id', 'u.name', 'u.email'])->unique('id')->values()->all(),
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
        $imap = $probe->imap($host->imap_host, $host->imap_port, $host->imap_encryption);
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
            'mailbox' => app(MailAccountResource::class)->present($account->fresh(['host', 'users'])),
        ]);
    }

    /** Who may use a mailbox, all at once: the list replaces the old one. */
    public function users(Request $request, string $id): JsonResponse
    {
        $this->allow('mail.accounts.manage');
        $account = MailAccount::query()->findOrFail($id);
        $company = $this->company();
        $data = $request->validate([
            'users' => ['present', 'array', 'max:500'],
            'users.*.user_id' => ['required', 'string', 'distinct', Rule::exists('company_users', 'user_id')->where('company_id', $company)],
            'users.*.can_send' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($account, $data, $company): void {
            $keep = collect($data['users'])->pluck('user_id')->all();
            MailAccountUser::query()->where('mail_account_id', $account->id)->whereNotIn('user_id', $keep)->delete();
            foreach ($data['users'] as $line) {
                MailAccountUser::query()->updateOrCreate(
                    ['mail_account_id' => $account->id, 'user_id' => $line['user_id']],
                    ['company_id' => $company, 'can_send' => (bool) ($line['can_send'] ?? true), 'assigned_by' => $this->caller()->auditUserId()],
                );
            }
        });

        return ApiResponse::ok(app(MailAccountResource::class)->present($account->fresh(['host', 'users'])));
    }

    /**
     * Many mailboxes at once, pasted one per line: "address" or "address, name"
     * (comma or tab, as from Excel). Optionally each goes to the person whose
     * own sign-in address it is. Lines already there or not an address are
     * listed back, not stopped on.
     */
    public function bulk(Request $request): JsonResponse
    {
        $this->allow('mail.accounts.manage');
        $company = $this->company();
        $data = $request->validate([
            'mail_host_id' => ['required', 'string', Rule::exists('mail_hosts', 'id')->where('company_id', $company)],
            'lines' => ['required', 'string', 'max:200000'],
            'assign_same_email' => ['sometimes', 'boolean'],
        ]);
        $host = MailHost::query()->findOrFail($data['mail_host_id']);
        if ($host->auth_mode !== 'MASTER') {
            throw ValidationException::withMessages(['mail_host_id' => __('mail.v.bulk_needs_master')]);
        }

        $existing = MailAccount::query()->pluck('email')->flip();
        $people = ($data['assign_same_email'] ?? false)
            ? DB::table('users as u')->join('company_users as cu', 'cu.user_id', '=', 'u.id')->where('cu.company_id', $company)->where('cu.status', 'ACTIVE')
                ->get(['u.id', 'u.email'])->mapWithKeys(fn ($u): array => [strtolower((string) $u->email) => $u->id])
            : collect();
        $created = [];
        $skipped = [];
        $actor = $this->caller()->auditUserId();

        DB::transaction(function () use ($data, $host, $company, $existing, $people, $actor, &$created, &$skipped): void {
            foreach (preg_split('/\R/u', $data['lines']) ?: [] as $n => $raw) {
                $raw = trim($raw);
                if ($raw === '') {
                    continue;
                }
                $parts = array_map('trim', preg_split('/[\t,;]/', $raw) ?: []);
                $email = strtolower($parts[0] ?? '');
                $name = $parts[1] ?? null;
                if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    $skipped[] = ['line' => $n + 1, 'text' => $raw, 'reason' => 'NOT_AN_ADDRESS'];

                    continue;
                }
                if ($existing->has($email)) {
                    $skipped[] = ['line' => $n + 1, 'text' => $raw, 'reason' => 'ALREADY_THERE'];

                    continue;
                }
                $account = MailAccount::query()->create([
                    'company_id' => $company, 'mail_host_id' => $host->id, 'email' => $email, 'display_name' => $name ?: null,
                    'login' => strstr($email, '@', true) ?: $email, 'created_by' => $actor,
                ]);
                $existing->put($email, true);
                $owner = $people->get($email);
                if ($owner !== null) {
                    MailAccountUser::query()->create(['company_id' => $company, 'mail_account_id' => $account->id, 'user_id' => $owner, 'can_send' => true, 'assigned_by' => $actor]);
                }
                $created[] = ['email' => $email, 'assigned' => $owner !== null];
            }
        });

        return ApiResponse::ok(['created' => $created, 'skipped' => $skipped]);
    }

    /** The mail screen: the mailboxes given to the caller. */
    public function mine(): JsonResponse
    {
        $this->allow('mail.use');
        $user = $this->caller()->auditUserId();
        $rows = MailAccount::query()->where('active', true)
            ->whereHas('grants', fn ($q) => $q->where('user_id', $user))
            ->with(['grants' => fn ($q) => $q->where('user_id', $user)])->orderBy('email')->get();

        return ApiResponse::ok($rows->map(fn (MailAccount $a): array => [
            'id' => $a->id, 'email' => $a->email, 'display_name' => $a->display_name, 'status' => $a->status,
            'can_send' => (bool) ($a->grants->first()?->can_send ?? false), 'inbox_messages' => $a->inbox_messages,
        ])->values()->all());
    }

    private function company(): string
    {
        return app(TenantContext::class)->companyId();
    }
}
