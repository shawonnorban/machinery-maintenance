<?php

declare(strict_types=1);

namespace App\Modules\Notification\Support;

use App\Modules\Notification\Jobs\SendMobilePush;
use App\Modules\Notification\Models\Notification;
use App\Modules\Notification\Models\PushDevice;
use Illuminate\Support\Facades\Log;

/**
 * Notifications to the phone (user, 2026-12-03: "সব নোটিফিকেশন"): every bell
 * notification, and every chat message, goes to the person's phones as a
 * push — sent from the queue so nothing waits on Firebase. The phone files
 * it under a channel the person can silence in Android's settings:
 *
 *  - `chat` — a chat message;
 *  - `trips` — a driver's trip (always with sound, even at night);
 *  - `approvals` — something waiting for the person to approve, or decided;
 *  - `general` — everything else.
 *
 * Every push comes with sound, day and night (the user, 2026-12-03).
 */
final class MobilePush
{
    private const TRIPS = ['TMS_TRIP_ASSIGNED'];

    private const APPROVALS = ['APPROVAL_REQUESTED', 'APPROVAL_DECIDED', 'APPROVAL_OVERDUE', 'BREAKDOWN_AWAITING_APPROVAL', 'MP_QUOTATION_APPROVED'];

    /** A bell notification just written: its push, from the queue, when the person has a phone. */
    public static function notification(Notification $n): void
    {
        try {
            if (Fcm::enabled() && PushDevice::query()->where('user_id', $n->user_id)->exists()) {
                SendMobilePush::dispatch('notification', $n->id);
            }
        } catch (\Throwable $e) {
            Log::warning('mobile push not queued', ['notification' => $n->id, 'error' => $e->getMessage()]);
        }
    }

    /** A chat message: its push to those it reaches (the same people as the browser's), from the queue. @param list<string> $userIds */
    public static function chat(string $companyId, string $messageId, array $userIds): void
    {
        try {
            if ($userIds !== [] && Fcm::enabled() && PushDevice::query()->whereIn('user_id', $userIds)->exists()) {
                SendMobilePush::dispatch('chat', $messageId, $userIds, $companyId);
            }
        } catch (\Throwable $e) {
            Log::warning('mobile chat push not queued', ['message' => $messageId, 'error' => $e->getMessage()]);
        }
    }

    /** The channel a push is filed under. */
    public static function channel(string $kind, ?string $eventType = null): string
    {
        if ($kind === 'chat') {
            return 'chat';
        }
        if (in_array($eventType, self::TRIPS, true)) {
            return 'trips';
        }

        return in_array($eventType, self::APPROVALS, true) ? 'approvals' : 'general';
    }

    /**
     * The v1 message for a phone: what Android shows, and what the app reads
     * when it is pressed (`data`, strings only).
     *
     * @param  array<string, scalar|null>  $data
     * @return array<string, mixed>
     */
    public static function message(string $title, string $body, string $channel, string $tag, array $data): array
    {
        return [
            'notification' => ['title' => $title, 'body' => $body],
            'data' => array_map(fn ($v) => (string) ($v ?? ''), $data + ['channel' => $channel]),
            'android' => [
                'priority' => 'HIGH',
                'notification' => ['channel_id' => $channel, 'tag' => $tag, 'icon' => 'notification_icon', 'color' => '#2563EB', 'default_sound' => true],
            ],
        ];
    }
}
