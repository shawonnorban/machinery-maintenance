<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Support;

use App\Modules\Identity\Models\MailService;
use App\Modules\OrderSummary\Models\OsChange;
use App\Modules\OrderSummary\Models\OsMailSetting;
use App\Modules\OrderSummary\Models\OsOrder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Order Summary's edit mail (AnnotechERP 32, the user's decision of
 * 2026-11-18): only edits — which order, which column, what it was and what
 * it is now, who changed it and when — sent at the times of day the admin
 * set (Mail Schedule), each time holding every edit not mailed yet. Each
 * person gets only the orders of buyers under them (OrderScope): a
 * merchandiser their buyers, a team head their team's, a department head
 * their department's; nobody is sent an empty mail. It goes through the
 * company's Mail Service Configuration (the chosen service, else the default).
 */
final class MailDigest
{
    /** The slot due now ('Y-m-d H:i'), or null when none is (in the factory's time). */
    public static function dueSlot(OsMailSetting $s, CarbonImmutable $now): ?string
    {
        if (! $s->enabled || empty($s->times)) {
            return null;
        }
        $local = $now->setTimezone(Sheet::TIMEZONE);
        $due = null;
        foreach ($s->times as $t) {
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $t)) {
                continue;
            }
            $slot = $local->format('Y-m-d').' '.$t;
            if ($t <= $local->format('H:i') && ($due === null || $slot > $due)) {
                $due = $slot;
            }
        }

        return $due !== null && $due !== $s->last_slot ? $due : null;
    }

    /**
     * Send what is due for one company (its tenant context set by the
     * caller). `$force` sends now whatever is waiting, slot or not (Test).
     *
     * @return array{sent: int, changes: int, skipped?: string}
     */
    public static function run(string $companyId, CarbonImmutable $now, bool $force = false): array
    {
        $s = OsMailSetting::query()->where('company_id', $companyId)->first();
        $slot = $s ? self::dueSlot($s, $now) : null;
        if (! $force && $slot === null) {
            return ['sent' => 0, 'changes' => 0];
        }
        $service = MailService::query()->where('company_id', $companyId)->where('active', true)
            ->when($s?->mail_service_id, fn ($q, $id) => $q->whereKey($id), fn ($q) => $q->orderByDesc('is_default'))->first();
        if (! $service) {
            return ['sent' => 0, 'changes' => 0, 'skipped' => 'no_mail_service'];
        }
        $changes = OsChange::query()->where('company_id', $companyId)->where('kind', 'EDIT')->whereNull('mailed_at')->where('changed_at', '<=', $now)->orderBy('changed_at')->get();
        // The template may carry only some columns' edits; the rest are passed over, marked as mailed all the same.
        $template = MailTemplate::of($s, 'digest');
        $mailed = $template['columns'] === [] ? $changes : $changes->filter(fn ($c) => in_array($c->column_key, $template['columns'], true))->values();
        $sent = 0;
        if ($mailed->isNotEmpty()) {
            $orders = OsOrder::withTrashed()->whereKey($mailed->pluck('order_id')->unique())->get()->keyBy('id');
            $users = DB::table('users')->pluck('name', 'id');
            $byUser = [];
            foreach ($mailed->groupBy('buyer_id') as $buyer => $rows) {
                if ($buyer === '' || $buyer === null) {
                    continue;
                }
                foreach (OrderScope::recipientsFor((string) $buyer) as $u) {
                    $byUser[$u] = ($byUser[$u] ?? collect())->merge($rows);
                }
            }
            $mailer = self::mailer($service);
            $emails = DB::table('users')->whereIn('id', array_keys($byUser))->where('status', 'ACTIVE')->pluck('email', 'id');
            $company = MailTemplate::company($companyId);
            foreach ($byUser as $userId => $rows) {
                if (empty($emails[$userId])) {
                    continue;
                }
                // Only the columns this person may see (Column Access); nothing left, no mail.
                [$mine, $rows] = MailTemplate::forPerson($companyId, (string) $userId, $rows);
                if ($rows->isEmpty()) {
                    continue;
                }
                [$subject, $html] = MailTemplate::render($template, $rows, $orders, $mine, $users, ['name' => $users[$userId] ?? '', 'company' => $company]);
                $mailer->to($emails[$userId])->send(new OrderEditDigestMail($html, $service, count($rows), $subject));
                $sent++;
            }
        }
        OsChange::query()->whereKey($changes->pluck('id'))->update(['mailed_at' => $now]);
        if ($s && $slot !== null) {
            $s->forceFill(['last_slot' => $slot, 'last_sent_at' => $now])->save();
        }

        return ['sent' => $sent, 'changes' => $changes->count()];
    }

    /** A mailer on the company's SMTP service; the password comes from the environment variable it names. */
    public static function mailer(MailService $m): \Illuminate\Contracts\Mail\Mailer
    {
        $name = 'os_digest_'.$m->id;
        // Through a company mailbox (Mail step 6): its own server and login, the copy in its Sent.
        if ($m->send_via === 'MAILBOX' && $m->mail_account_id) {
            config(["mail.mailers.{$name}" => ['transport' => 'webmail', 'account' => $m->mail_account_id]]);
            app('mail.manager')->purge($name);

            return Mail::mailer($name);
        }
        config(["mail.mailers.{$name}" => [
            'transport' => 'smtp', 'host' => $m->smtp_host, 'port' => (int) $m->port, 'encryption' => $m->encryption ?: null,
            'username' => $m->smtp_username, 'password' => env($m->password_env), 'timeout' => 30,
        ]]);
        app('mail.manager')->purge($name);

        return Mail::mailer($name);
    }
}
