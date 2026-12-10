<?php

declare(strict_types=1);

namespace App\Modules\Notification\Http\Controllers\Api;

use App\Modules\Notification\Models\PushDevice;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The app's phone token (2026-12-03: notifications to the phone): kept on
 * sign-in — one row per phone, moved to whoever signs in on it now — and
 * dropped on sign-out. Every signed-in person, a driver's app included.
 */
class PushDeviceApiController extends ApiController
{
    public function store(Request $request): JsonResponse
    {
        abort_if($this->caller()->isMachine() || ! $this->caller()->auditUserId(), 403);
        $data = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:4096'],
            'platform' => ['nullable', 'string', 'in:android,ios'],
            'app_version' => ['nullable', 'string', 'max:16'],
        ]);
        $device = PushDevice::query()->updateOrCreate(['token_hash' => hash('sha256', $data['token'])], [
            'token' => $data['token'], 'user_id' => $this->caller()->auditUserId(), 'company_id' => $this->caller()->companyId,
            'platform' => $data['platform'] ?? 'android', 'app_version' => $data['app_version'] ?? null, 'last_seen_at' => now(),
        ]);

        return ApiResponse::ok(['id' => $device->id]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $token = (string) $request->validate(['token' => ['required', 'string', 'max:4096']])['token'];
        PushDevice::query()->where('token_hash', hash('sha256', $token))->where('user_id', $this->caller()->auditUserId())->delete();

        return ApiResponse::noContent();
    }
}
