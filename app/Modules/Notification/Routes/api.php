<?php

declare(strict_types=1);

use App\Modules\Notification\Http\Controllers\Api\EscalationRuleApiController;
use App\Modules\Notification\Http\Controllers\Api\NotificationApiController;
use App\Modules\Notification\Http\Controllers\Api\PushDeviceApiController;
use Illuminate\Support\Facades\Route;

/*
 * A person's own notifications (API 19).
 */

Route::middleware(['api.auth', 'throttle:api'])->group(function (): void {
    Route::get('/notifications', [NotificationApiController::class, 'index'])->name('notifications.index');
    // The app's phone token for push notifications (2026-12-03).
    Route::post('/push-devices', [PushDeviceApiController::class, 'store'])->name('push-devices.store');
    Route::delete('/push-devices', [PushDeviceApiController::class, 'destroy'])->name('push-devices.destroy');
    Route::post('/notifications/{notification}/read', [NotificationApiController::class, 'markRead'])
        ->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationApiController::class, 'markAllRead'])
        ->name('notifications.read-all');
    Route::post('/notifications/{notification}/acknowledge', [NotificationApiController::class, 'acknowledge'])
        ->name('notifications.acknowledge');

    Route::get('/notification-preferences', [NotificationApiController::class, 'preferences'])
        ->name('notification-preferences.show');
    Route::patch('/notification-preferences', [NotificationApiController::class, 'savePreferences'])
        ->name('notification-preferences.update');

    Route::get('/escalation-rules', [EscalationRuleApiController::class, 'index'])->name('escalation-rules.index');
    Route::post('/escalation-rules', [EscalationRuleApiController::class, 'store'])->name('escalation-rules.store');
    Route::post('/escalation-rules/{rule}/toggle', [EscalationRuleApiController::class, 'toggle'])
        ->name('escalation-rules.toggle');
    Route::delete('/escalation-rules/{rule}', [EscalationRuleApiController::class, 'destroy'])
        ->name('escalation-rules.destroy');
});
