<?php

declare(strict_types=1);

namespace App\Modules\Notification\Models;

use App\Shared\Models\BaseModel;

/** A phone the app is signed in on, by its FCM token (2026-12-03). */
class PushDevice extends BaseModel
{
    protected $table = 'push_devices';

    protected $fillable = ['company_id', 'user_id', 'token', 'token_hash', 'platform', 'app_version', 'last_seen_at', 'last_sent_at'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'immutable_datetime', 'last_sent_at' => 'immutable_datetime'];
    }
}
