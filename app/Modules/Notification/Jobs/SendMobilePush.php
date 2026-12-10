<?php

declare(strict_types=1);

namespace App\Modules\Notification\Jobs;

use App\Modules\Chat\Models\Chat;
use App\Modules\Chat\Models\ChatMessage;
use App\Modules\Chat\Support\ChatPeople;
use App\Modules\Chat\Support\ChatWebPush;
use App\Modules\Notification\Models\Notification;
use App\Modules\Notification\Models\PushDevice;
use App\Modules\Notification\Support\Fcm;
use App\Modules\Notification\Support\MobilePush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One push to a person's phones (2026-12-03): a bell notification
 * (`notification`, its id) — already written in the person's language — or a
 * chat message (`chat`, its id and the people it reaches). A phone whose
 * token FCM no longer knows is forgotten.
 */
class SendMobilePush implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 2;

    /** @param list<string> $userIds */
    public function __construct(public string $kind, public string $id, public array $userIds = [], public ?string $companyId = null) {}

    public function handle(): void
    {
        $this->kind === 'chat' ? $this->chat() : $this->notification();
    }

    private function notification(): void
    {
        $n = Notification::query()->withoutGlobalScopes()->find($this->id);
        if ($n === null || $n->read_at !== null) {
            return;
        }
        // The person's phones signed in to this company (a platform notice, with no company, to every one).
        $devices = PushDevice::query()->where('user_id', $n->user_id)
            ->when($n->company_id, fn ($q, $company) => $q->where(fn ($w) => $w->whereNull('company_id')->orWhere('company_id', $company)))->get();
        $channel = MobilePush::channel('notification', $n->event_type);
        $message = MobilePush::message((string) $n->title, Str::limit((string) $n->body, 240), $channel, 'n-'.$n->id, [
            'type' => 'notification', 'notification_id' => $n->id, 'event_type' => $n->event_type, 'action_url' => $n->action_url,
            'entity_type' => $n->entity_type, 'entity_id' => $n->entity_id, 'body' => Str::limit((string) $n->body, 500),
        ]);
        $this->deliver($devices, fn () => $message);
    }

    private function chat(): void
    {
        $m = ChatMessage::query()->withoutGlobalScopes()->with('file')->find($this->id);
        if ($m === null || $m->deleted_at !== null) {
            return;
        }
        $chat = Chat::query()->withoutGlobalScopes()->find($m->chat_id);
        $devices = PushDevice::query()->whereIn('user_id', $this->userIds)->where(fn ($q) => $q->whereNull('company_id')->orWhere('company_id', $this->companyId))->get();
        $locales = DB::table('users')->whereIn('id', $devices->pluck('user_id')->unique())->pluck('locale', 'id');
        $sender = ChatPeople::card((string) $this->companyId, $m->user_id)['name'] ?? '';
        $channel = MobilePush::channel('chat');
        $this->deliver($devices, function (PushDevice $d) use ($m, $chat, $sender, $locales, $channel): array {
            $locale = in_array($locales[$d->user_id] ?? 'en', ['en', 'bn'], true) ? $locales[$d->user_id] : 'en';
            $p = ChatWebPush::payload($m, $chat, $sender, $locale);

            return MobilePush::message($p['title'], $p['body'], $channel, 'chat-'.$m->chat_id, ['type' => 'chat', 'chat_id' => $m->chat_id, 'message_id' => $m->id]);
        });
    }

    /** @param \Illuminate\Support\Collection<int, PushDevice> $devices @param callable(PushDevice): array<string, mixed> $build */
    private function deliver($devices, callable $build): void
    {
        $gone = [];
        $sent = [];
        foreach ($devices as $device) {
            $result = Fcm::send($device->token, $build($device));
            if ($result === Fcm::GONE) {
                $gone[] = $device->id;
            } elseif ($result === true) {
                $sent[] = $device->id;
            }
        }
        if ($gone !== []) {
            PushDevice::query()->whereIn('id', $gone)->delete();
        }
        if ($sent !== []) {
            PushDevice::query()->whereIn('id', $sent)->update(['last_sent_at' => now()]);
        }
    }
}
