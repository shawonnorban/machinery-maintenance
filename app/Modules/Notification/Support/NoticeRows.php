<?php

declare(strict_types=1);

namespace App\Modules\Notification\Support;

use App\Modules\Api\Support\ApiCaller;
use App\Modules\Notification\Models\Notification;
use Illuminate\Http\Request;

/**
 * The rows one notification is about (user, 2026-12-04: "a click on a
 * notification shows only what it is about"). A notice that covers several
 * rows of a list — a save of five orders, the morning's pending budgets —
 * keeps their ids in its data (`rows`), and its link carries `?notice=<id>`;
 * the list it opens then shows those rows and nothing else. The ids stay out
 * of the link itself (action_url holds 255 characters) and out of the API's
 * notification summaries (data_json is never sent to a client).
 *
 * A notice about a single record needs no list: its entity id is the row.
 * Only the reader's own notification counts: someone else's id, or one with
 * no rows, leaves the list as it was.
 */
final class NoticeRows
{
    public const KEY = 'rows';

    /** @var array<string, list<string>|null> notice id => rows, per request */
    private static array $read = [];

    /** @return list<string>|null the rows of the `notice` the request names, or null when it names none of the caller's */
    public static function of(Request $request): ?array
    {
        $id = $request->query('notice');
        if (! is_string($id) || strlen($id) !== 26) {
            return null;
        }
        $user = rescue(fn () => app(ApiCaller::class)->user, null, false);
        if ($user === null) {
            return null;
        }
        $key = $user->id.':'.$id;
        if (! array_key_exists($key, self::$read)) {
            $n = Notification::query()->whereKey($id)->where('user_id', $user->id)->first(['id', 'data_json', 'entity_id']);
            $data = $n?->data_json;
            $rows = is_array($data) && is_array($data[self::KEY] ?? null) ? array_values(array_filter($data[self::KEY], fn ($r) => is_string($r) && strlen($r) === 26)) : null;
            // A notice about one record (a trip, a shipment, a quotation) needs no list of its own: its entity is the row.
            if ($rows === null && $n?->entity_id) {
                $rows = [trim((string) $n->entity_id)];
            }
            self::$read[$key] = $rows;
        }

        return self::$read[$key];
    }

    /** `$url` with `notice=<id>` added. */
    public static function link(string $url, string $noticeId): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').'notice='.$noticeId;
    }
}
