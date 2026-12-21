<?php

declare(strict_types=1);

namespace App\Modules\Mail\Http\Controllers\Api;

use App\Modules\Mail\Jobs\SyncMailbox;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Support\MailStorage;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Mail → Setup → Sync Monitor (AnnotechERP 40, step 2): each mailbox's sync —
 * where it stands, how much of its history is in, what failed — and a sync
 * started by hand.
 */
class MailSyncApiController extends ApiController
{
    public function index(): JsonResponse
    {
        $this->allowEither('mail.monitor', 'mail.accounts.manage');
        $folders = DB::table('mail_folders')->whereIn('mail_account_id', MailAccount::query()->select('id'))
            ->groupBy('mail_account_id')
            ->selectRaw('mail_account_id, count(*) as folders, sum(server_messages) as server_messages, sum(local_messages) as local_messages,
                sum(local_unread) as local_unread, sum(coalesce(window_messages, 0)) as window_messages, bool_and(backfill_done or last_uid is null) as backfill_done,
                count(last_error) as folder_errors')
            ->get()->keyBy('mail_account_id');
        $attachments = DB::table('mail_attachments as a')->join('mail_messages as m', 'm.id', '=', 'a.mail_message_id')
            ->whereIn('m.mail_account_id', MailAccount::query()->select('id'))->groupBy('m.mail_account_id')
            ->selectRaw("m.mail_account_id, sum(case when a.state = 'QUEUED' then 1 else 0 end) as queued, sum(case when a.state = 'STORED' then coalesce(a.stored_size, 0) else 0 end) as stored_bytes,
                sum(case when a.state = 'FAILED' then 1 else 0 end) as failed")
            ->get()->keyBy('mail_account_id');

        $rows = MailAccount::query()->with(['host:id,name', 'user:id,name'])->orderBy('email')->get()->map(function (MailAccount $a) use ($folders, $attachments): array {
            $f = $folders->get($a->id);
            $att = $attachments->get($a->id);
            $window = (int) ($f->window_messages ?? 0);
            $local = (int) ($f->local_messages ?? 0);

            return [
                'id' => $a->id, 'email' => $a->email, 'user_name' => $a->user?->name, 'display_name' => $a->display_name, 'server' => $a->host?->name,
                'active' => $a->active, 'sync_enabled' => $a->sync_enabled, 'status' => $a->status, 'sync_state' => $a->sync_enabled && $a->active && $a->user_id !== null ? $a->sync_state : 'OFF',
                'last_sync_at' => $a->last_sync_at?->toIso8601String(), 'last_sync_ok_at' => $a->last_sync_ok_at?->toIso8601String(),
                'next_sync_at' => $a->next_sync_at?->toIso8601String(), 'last_sync_ms' => $a->last_sync_ms, 'last_sync_new' => $a->last_sync_new,
                'fail_count' => $a->fail_count, 'sync_error' => $a->sync_error,
                'folders' => (int) ($f->folders ?? 0), 'server_messages' => (int) ($f->server_messages ?? 0), 'local_messages' => $local,
                'unread' => (int) ($f->local_unread ?? 0), 'window_messages' => $window,
                'progress' => $f === null ? 0 : ($window > 0 ? min(100, (int) floor($local * 100 / $window)) : (($f->backfill_done ?? false) ? 100 : 0)),
                'backfill_done' => (bool) ($f->backfill_done ?? false), 'folder_errors' => (int) ($f->folder_errors ?? 0),
                'attachments_queued' => (int) ($att->queued ?? 0), 'attachments_failed' => (int) ($att->failed ?? 0),
                'stored_mb' => round(((int) ($att->stored_bytes ?? 0)) / 1048576, 1),
            ];
        })->values();

        return ApiResponse::ok([
            'rows' => $rows->all(),
            'totals' => [
                'mailboxes' => $rows->count(), 'syncing' => $rows->whereIn('sync_state', ['QUEUED', 'RUNNING'])->count(),
                'errors' => $rows->where('sync_state', 'ERROR')->count(), 'messages' => $rows->sum('local_messages'),
                'stored_mb' => round($rows->sum('stored_mb'), 1), 'storage' => MailStorage::of(app(TenantContext::class)->companyId()), 'backfill_open' => $rows->where('backfill_done', false)->where('folders', '>', 0)->count(),
            ],
        ]);
    }

    /** Sync one mailbox now, on the queue; `backfill` brings older mail in without waiting for the night. */
    public function sync(Request $request, string $id): JsonResponse
    {
        $this->allowEither('mail.monitor', 'mail.accounts.manage');
        $data = $request->validate(['backfill' => ['sometimes', 'boolean']]);
        $account = MailAccount::query()->findOrFail($id);
        if (! $account->active || ! $account->sync_enabled || $account->user_id === null) {
            return ApiResponse::ok(['queued' => false]);
        }
        $account->forceFill(['sync_state' => 'QUEUED', 'next_sync_at' => now(), 'fail_count' => 0])->save();
        SyncMailbox::dispatch($account->id, $account->company_id, (bool) ($data['backfill'] ?? false));

        return ApiResponse::ok(['queued' => true]);
    }
}
