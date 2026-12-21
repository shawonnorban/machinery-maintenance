<?php

declare(strict_types=1);

use App\Modules\Mail\Http\Controllers\Api\ComposeApiController;
use App\Modules\Mail\Http\Controllers\Api\MailboxApiController;
use App\Modules\Mail\Http\Controllers\Api\MailLinkApiController;
use App\Modules\Mail\Http\Controllers\Api\MailPlatformApiController;
use App\Modules\Mail\Http\Controllers\Api\MailSetupApiController;
use App\Modules\Mail\Http\Controllers\Api\MailSharedApiController;
use App\Modules\Mail\Http\Controllers\Api\MailSyncApiController;
use Illuminate\Support\Facades\Route;

/*
 * Mail (AnnotechERP 40). The Mail Server and Mailboxes lists live in the ERP
 * resource registry (`/erp/mail-servers`, `/erp/mail-mailboxes`); step 1's
 * setup actions here. A mail account is one person's own (user, 2026-12-20).
 */
Route::middleware(['api.auth', 'throttle:api'])->prefix('mail')->name('mail.')->group(function (): void {
    Route::get('/options', [MailSetupApiController::class, 'options'])->name('options');
    Route::post('/servers/{id}/probe', [MailSetupApiController::class, 'probe'])->name('servers.probe');
    Route::post('/servers/{id}/trust', [MailSetupApiController::class, 'trust'])->name('servers.trust');
    Route::post('/mailboxes/bulk', [MailSetupApiController::class, 'bulk'])->name('mailboxes.bulk');
    Route::post('/mailboxes/{id}/test', [MailSetupApiController::class, 'test'])->name('mailboxes.test');
    // Step 2: sync.
    Route::get('/monitor', [MailSyncApiController::class, 'index'])->name('monitor');
    Route::post('/mailboxes/{id}/sync', [MailSyncApiController::class, 'sync'])->name('mailboxes.sync');
    // Step 3: the mail screen — only the caller's own account.
    Route::get('/workspace', [MailboxApiController::class, 'workspace'])->name('workspace');
    Route::get('/messages', [MailboxApiController::class, 'messages'])->name('messages.index');
    Route::post('/messages/flags', [MailboxApiController::class, 'flags'])->name('messages.flags');
    Route::post('/messages/move', [MailboxApiController::class, 'move'])->name('messages.move');
    Route::post('/messages/bodies', [MailboxApiController::class, 'bodies'])->name('messages.bodies');
    Route::get('/messages/{id}', [MailboxApiController::class, 'show'])->name('messages.show');
    Route::get('/attachments/{id}', [MailboxApiController::class, 'attachment'])->name('attachments.show');
    Route::post('/refresh', [MailboxApiController::class, 'refresh'])->name('refresh');
    Route::post('/messages/level', [MailboxApiController::class, 'place'])->name('messages.level');
    Route::post('/levels', [MailboxApiController::class, 'storeLevel'])->name('levels.store');
    Route::patch('/levels/{id}', [MailboxApiController::class, 'updateLevel'])->name('levels.update');
    Route::delete('/levels/{id}', [MailboxApiController::class, 'destroyLevel'])->name('levels.destroy');
    // Step 4: writing and sending.
    Route::get('/compose', [ComposeApiController::class, 'start'])->name('compose.start');
    Route::get('/outgoing', [ComposeApiController::class, 'index'])->name('outgoing.index');
    Route::post('/outgoing', [ComposeApiController::class, 'save'])->name('outgoing.save');
    Route::post('/outgoing/send', [ComposeApiController::class, 'send'])->name('outgoing.send');
    Route::get('/outgoing/{id}', [ComposeApiController::class, 'show'])->name('outgoing.show');
    Route::delete('/outgoing/{id}', [ComposeApiController::class, 'destroy'])->name('outgoing.destroy');
    Route::post('/uploads', [ComposeApiController::class, 'upload'])->name('uploads.store');
    Route::delete('/uploads/{id}', [ComposeApiController::class, 'dropUpload'])->name('uploads.destroy');
    Route::get('/suggest', [ComposeApiController::class, 'suggest'])->name('suggest');
    Route::get('/contacts', [ComposeApiController::class, 'contacts'])->name('contacts.index');
    Route::post('/contacts', [ComposeApiController::class, 'saveContact'])->name('contacts.store');
    Route::patch('/contacts/{id}', [ComposeApiController::class, 'saveContact'])->name('contacts.update');
    Route::delete('/contacts/{id}', [ComposeApiController::class, 'dropContact'])->name('contacts.destroy');
    Route::get('/signatures', [ComposeApiController::class, 'signatures'])->name('signatures.index');
    Route::post('/signatures', [ComposeApiController::class, 'saveSignature'])->name('signatures.store');
    Route::patch('/signatures/{id}', [ComposeApiController::class, 'saveSignature'])->name('signatures.update');
    Route::delete('/signatures/{id}', [ComposeApiController::class, 'dropSignature'])->name('signatures.destroy');
    // Step 6: the mail and the rest of the ERP.
    Route::get('/records', [MailLinkApiController::class, 'records'])->name('records');
    Route::post('/messages/{id}/links', [MailLinkApiController::class, 'store'])->name('links.store');
    Route::delete('/messages/{id}/links/{link}', [MailLinkApiController::class, 'destroy'])->name('links.destroy');
    Route::post('/messages/{id}/ai-import', [MailLinkApiController::class, 'aiImport'])->name('messages.ai_import');
    // Always show pictures from a sender (plan §4.3): one's own list.
    Route::post('/picture-senders', [MailboxApiController::class, 'trustSender'])->name('picture-senders.store');
    Route::delete('/picture-senders', [MailboxApiController::class, 'untrustSender'])->name('picture-senders.destroy');
});

// The platform: how much attachment space a customer may keep (plan §1, Storage).
Route::middleware(['platform.auth', 'throttle:api'])->prefix('platform')->name('platform.')->group(function (): void {
    Route::get('/tenants/{company}/mail-storage', [MailPlatformApiController::class, 'show'])->name('tenants.mail-storage.show');
    Route::put('/tenants/{company}/mail-storage', [MailPlatformApiController::class, 'update'])->name('tenants.mail-storage.update');
});

// A file sent as a link (too big for the mail server): no login, the signed 30-day URL is the key.
Route::middleware(['signed', 'throttle:60,1'])->get('/public/mail/shared/{id}', [MailSharedApiController::class, 'show'])->name('public.mail.shared');
