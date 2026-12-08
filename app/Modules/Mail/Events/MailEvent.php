<?php

declare(strict_types=1);

namespace App\Modules\Mail\Events;

use App\Shared\Broadcasting\AdvisoryBroadcast;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Something changed in a person's mail (Mail, AnnotechERP 40, step 3), on
 * their own `user.{id}` channel — the one the chat already uses. One event
 * per person per sync run, never one per mail (plan 40/01 §3.5): `new` with
 * how many came and the newest one's sender and subject for the toast.
 */
class MailEvent implements ShouldBroadcastNow
{
    use AdvisoryBroadcast;

    /** @param  array<string, mixed>  $data */
    public function __construct(public readonly string $userId, public readonly string $kind, public readonly array $data = []) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('user.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'mail.event';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['kind' => $this->kind, 'data' => $this->data];
    }
}
