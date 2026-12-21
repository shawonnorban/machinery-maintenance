<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use App\Modules\Erp\Support\SheetNotices;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A company's attachment space here against the limit the platform set (Mail,
 * AnnotechERP 40; plan §1 Storage). Attachments kept on our disk count; mail
 * text does not (it is small and always kept for the history window). At the
 * limit, sync stops bringing attachments in by itself — a click still opens
 * one from the mail server — and the company's mail admins hear of it once,
 * again only after it has fallen below 90 % and filled up anew.
 */
final class MailStorage
{
    /** @return array{used_mb: float, limit_mb: ?int, full: bool, warned_at: ?string} */
    public static function of(string $companyId): array
    {
        $row = DB::table('mail_storage_limits')->where('company_id', $companyId)->first(['limit_mb', 'warned_at']);
        $used = self::usedBytes($companyId);
        $limit = $row?->limit_mb !== null ? (int) $row->limit_mb : null;

        return ['used_mb' => round($used / 1048576, 1), 'limit_mb' => $limit, 'full' => $limit !== null && $used >= $limit * 1048576, 'warned_at' => $row?->warned_at];
    }

    public static function full(string $companyId): bool
    {
        return self::of($companyId)['full'];
    }

    /** The bytes of attachments kept on our disk; counted at most every five minutes. */
    public static function usedBytes(string $companyId, bool $fresh = false): int
    {
        $count = fn (): int => (int) DB::table('mail_attachments')->where('company_id', $companyId)->where('state', 'STORED')->sum('stored_size');
        if ($fresh) {
            Cache::forget('mail-storage-used:'.$companyId);
        }

        return (int) Cache::remember('mail-storage-used:'.$companyId, 300, $count);
    }

    /** The platform sets (or, null, lifts) the limit. */
    public static function setLimit(string $companyId, ?int $limitMb, ?string $by): void
    {
        $id = DB::table('mail_storage_limits')->where('company_id', $companyId)->value('id') ?? strtolower((string) Str::ulid());
        DB::table('mail_storage_limits')->updateOrInsert(['company_id' => $companyId], [
            'id' => $id, 'limit_mb' => $limitMb, 'warned_at' => null, 'set_by' => $by, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** After a sync: tells the mail admins once when the limit is reached (the tenant context is the company's). */
    public static function check(string $companyId): void
    {
        $now = self::of($companyId);
        if ($now['limit_mb'] === null) {
            return;
        }
        if (! $now['full']) {
            if ($now['warned_at'] !== null && $now['used_mb'] < $now['limit_mb'] * 0.9) {
                DB::table('mail_storage_limits')->where('company_id', $companyId)->update(['warned_at' => null]);
            }

            return;
        }
        if ($now['warned_at'] !== null) {
            return;
        }
        DB::table('mail_storage_limits')->where('company_id', $companyId)->update(['warned_at' => now()]);
        SheetNotices::send(SheetNotices::holders('mail.accounts.manage'), 'MAIL_STORAGE_FULL', fn () => [
            'used' => number_format($now['used_mb'] / 1024, 1), 'limit' => number_format($now['limit_mb'] / 1024, 1),
        ], '/mail/sync-monitor', 'WARNING');
    }
}
