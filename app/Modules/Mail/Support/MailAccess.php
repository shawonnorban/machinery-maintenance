<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailMessage;
use App\Shared\Http\Api\ApiException;
use App\Shared\Http\Api\ErrorCode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who may see which mail (Mail, AnnotechERP 40; the user, 2026-12-20): a
 * person's own account and nothing else. The admin sets the account (Mail →
 * Mail Accounts); having an active one is what opens the module — `mail.use`
 * comes from it, never from a role (PermissionResolver). Anybody else's mail
 * answers as not found, to an admin as well.
 */
final class MailAccess
{
    /** Whether the person has an active mail account in this company. */
    public static function holds(string $userId, string $companyId): bool
    {
        return DB::table('mail_accounts')->where('company_id', $companyId)->where('user_id', $userId)->where('active', true)->exists();
    }

    /** @return Collection<int, string> the person's active account: one id, or none */
    public static function accountIds(string $userId): Collection
    {
        return MailAccount::query()->where('user_id', $userId)->where('active', true)->pluck('id');
    }

    public static function message(string $userId, string $messageId): MailMessage
    {
        $message = MailMessage::query()->whereNull('hidden_at')->find($messageId);
        if ($message === null || ! self::accountIds($userId)->contains($message->mail_account_id)) {
            throw ApiException::of(ErrorCode::RESOURCE_NOT_FOUND);
        }

        return $message;
    }
}
