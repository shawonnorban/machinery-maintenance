<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailAccountUser;
use App\Modules\Mail\Models\MailMessage;
use App\Shared\Http\Api\ApiException;
use App\Shared\Http\Api\ErrorCode;
use Illuminate\Support\Collection;

/**
 * Who may see which mail (Mail, AnnotechERP 40, step 3): only the mailboxes
 * given to the person (Mailboxes → People), active, and for sending only
 * where "May send" is ticked. A mail of any other mailbox answers as not
 * found — not even its existence is told. An admin is no exception.
 */
final class MailAccess
{
    /** @return Collection<int, string> the person's active mailbox ids */
    public static function accountIds(string $userId): Collection
    {
        return MailAccountUser::query()->where('user_id', $userId)
            ->whereHas('account', fn ($q) => $q->where('active', true))->pluck('mail_account_id');
    }

    public static function account(string $userId, string $accountId): MailAccount
    {
        if (! self::accountIds($userId)->contains($accountId)) {
            throw ApiException::of(ErrorCode::RESOURCE_NOT_FOUND);
        }

        return MailAccount::query()->findOrFail($accountId);
    }

    public static function message(string $userId, string $messageId): MailMessage
    {
        $message = MailMessage::query()->whereNull('hidden_at')->find($messageId);
        if ($message === null || ! self::accountIds($userId)->contains($message->mail_account_id)) {
            throw ApiException::of(ErrorCode::RESOURCE_NOT_FOUND);
        }

        return $message;
    }

    public static function canSend(string $userId, string $accountId): bool
    {
        return MailAccountUser::query()->where('user_id', $userId)->where('mail_account_id', $accountId)->where('can_send', true)->exists();
    }
}
