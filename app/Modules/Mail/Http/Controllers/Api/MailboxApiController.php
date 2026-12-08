<?php

declare(strict_types=1);

namespace App\Modules\Mail\Http\Controllers\Api;

use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Jobs\PushMailActions;
use App\Modules\Mail\Jobs\SyncMailbox;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailAttachment;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailLevel;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Models\MailOutgoing;
use App\Modules\Mail\Models\MailPendingAction;
use App\Modules\Mail\Support\FolderCounts;
use App\Modules\Mail\Support\MailAccess;
use App\Modules\Mail\Support\MailHtml;
use App\Modules\Mail\Support\MailRecords;
use App\Modules\Mail\Sync\MessageStore;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiException;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Http\Api\ErrorCode;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The mail screen (Mail, AnnotechERP 40, step 3; Outlook look, user
 * 2026-12-05): the person's mailboxes and levels, a folder's or level's
 * mails page by page with search, one mail made safe to show, read / flag /
 * move / delete (done here at once, taken to the server on the mail queue),
 * attachments (from our disk, or fetched from the server when not kept), and
 * the person's own levels. Only the mailboxes given to the person, ever.
 */
class MailboxApiController extends ApiController
{
    private const PAGE = 60;

    /** The folder tree: the person's levels (under Inbox) and mailboxes with their folders and counts. */
    public function workspace(): JsonResponse
    {
        $this->allow('mail.use');
        $me = $this->me();
        $ids = MailAccess::accountIds($me);
        $this->opened($ids);

        $accounts = MailAccount::query()->whereIn('id', $ids)->with(['folders' => fn ($q) => $q->orderBy('sort')->orderBy('path')])->orderBy('email')->get();
        $send = DB::table('mail_account_users')->where('user_id', $me)->whereIn('mail_account_id', $ids)->pluck('can_send', 'mail_account_id');
        $inboxUnread = [];
        $mailboxes = $accounts->map(function (MailAccount $a) use ($send, &$inboxUnread): array {
            $inbox = $a->folders->firstWhere('kind', 'inbox');
            $inboxUnread[$a->id] = (int) ($inbox?->local_unread ?? 0);

            return [
                'id' => $a->id, 'email' => $a->email, 'display_name' => $a->display_name, 'can_send' => (bool) ($send[$a->id] ?? false),
                'status' => $a->status, 'sync_state' => $a->sync_state, 'last_sync_ok_at' => $a->last_sync_ok_at?->toIso8601String(),
                'folders' => $a->folders->map(fn (MailboxFolder $f): array => [
                    'id' => $f->id, 'name' => $f->name, 'kind' => $f->kind, 'selectable' => $f->selectable,
                    'depth' => $f->delimiter !== null ? substr_count($f->path, $f->delimiter) : 0,
                    'unread' => $f->local_unread, 'total' => $f->local_messages,
                ])->values()->all(),
            ];
        })->values();

        $levels = MailLevel::query()->where('user_id', $me)->with('accounts:id')->orderBy('sort')->orderBy('name')->get()
            ->map(function (MailLevel $l) use ($ids, $inboxUnread): array {
                $accounts = $l->accounts->pluck('id')->intersect($ids)->values();

                return ['id' => $l->id, 'name' => $l->name, 'color' => $l->color, 'sort' => $l->sort, 'account_ids' => $accounts->all(),
                    'unread' => $accounts->sum(fn (string $id): int => $inboxUnread[$id] ?? 0)];
            })->values();

        $outgoing = MailOutgoing::query()->where('user_id', $me)->whereIn('status', ['DRAFT', 'QUEUED', 'SENDING', 'FAILED'])
            ->selectRaw("sum(case when status = 'DRAFT' then 1 else 0 end) as drafts, sum(case when status <> 'DRAFT' then 1 else 0 end) as outbox, sum(case when status = 'FAILED' then 1 else 0 end) as failed")->first();

        return ApiResponse::ok([
            'me' => $me, 'mailboxes' => $mailboxes->all(), 'levels' => $levels->all(), 'inbox_unread' => array_sum($inboxUnread),
            'colors' => MailLevel::COLORS,
            // Step 6: what this person may join a mail to, and whether they may send one to AI Import.
            'link_types' => MailRecords::allowed($this->caller()), 'can_ai_import' => $this->caller()->can('aiimport.intake.manage'),
            'can_send' => $mailboxes->contains(fn (array $m): bool => $m['can_send']),
            'drafts' => (int) ($outgoing->drafts ?? 0), 'outbox' => (int) ($outgoing->outbox ?? 0), 'outbox_failed' => (int) ($outgoing->failed ?? 0),
        ]);
    }

    /**
     * A page of mails: one folder, a level's Inboxes, or all the person's
     * Inboxes; optionally searched and filtered. Newest first; `cursor`
     * continues after the last row of the page before.
     */
    public function messages(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $data = $request->validate([
            'folder' => ['nullable', 'string'], 'level' => ['nullable', 'string'],
            'q' => ['nullable', 'string', 'max:200'], 'filter' => ['nullable', Rule::in(['unread', 'flagged', 'attachments'])],
            'cursor' => ['nullable', 'string', 'max:200'],
            'link' => ['nullable', 'string', 'max:80', 'regex:/^[a-z]{2,6}:.+$/'],
        ]);
        $me = $this->me();
        $ids = MailAccess::accountIds($me);
        $this->opened($ids);
        // Step 6: the mails joined to one record ("os:26NCL00001"), in every folder of one's mailboxes.
        $link = isset($data['link']) ? explode(':', (string) $data['link'], 2) : null;
        $folders = $link ? MailboxFolder::query()->whereIn('mail_account_id', $ids)->pluck('id') : $this->scope($ids, $data['folder'] ?? null, $data['level'] ?? null, $me);

        $q = MailMessage::query()->whereIn('mail_folder_id', $folders)->whereNull('hidden_at');
        if ($link) {
            $q->whereExists(fn ($w) => $w->selectRaw('1')->from('mail_links as l')->whereColumn('l.mail_account_id', 'mail_messages.mail_account_id')
                ->whereRaw("l.message_key = coalesce(mail_messages.message_id, 'uid:' || mail_messages.mail_folder_id || ':' || mail_messages.uid)")
                ->where('l.type', $link[0])->where('l.ref', $link[1]));
        }
        if (($data['filter'] ?? null) === 'unread') {
            $q->where('is_read', false);
        } elseif (($data['filter'] ?? null) === 'flagged') {
            $q->where('is_flagged', true);
        } elseif (($data['filter'] ?? null) === 'attachments') {
            $q->where('has_attachments', true);
        }
        $this->search($q, (string) ($data['q'] ?? ''));
        if (! empty($data['cursor'])) {
            [$at, $id] = array_pad(explode('|', (string) base64_decode($data['cursor'], true), 2), 2, '');
            $q->where(fn (Builder $w) => $w->where('received_at', '<', $at)->orWhere(fn (Builder $x) => $x->where('received_at', $at)->where('id', '<', $id)));
        }
        $rows = $q->with(['account:id,email', 'folder:id,kind'])->orderByDesc('received_at')->orderByDesc('id')->limit(self::PAGE + 1)
            ->get(['id', 'mail_account_id', 'mail_folder_id', 'subject', 'from_name', 'from_email', 'to', 'preview', 'received_at', 'is_read', 'is_flagged', 'is_answered', 'has_attachments', 'thread_key']);
        $more = $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE);
        $last = $rows->last();

        return ApiResponse::ok([
            'rows' => $rows->map(fn (MailMessage $m): array => [
                'id' => $m->id, 'mailbox' => $m->account?->email, 'folder_kind' => $m->folder?->kind,
                'subject' => $m->subject, 'from_name' => $m->from_name, 'from_email' => $m->from_email,
                'to' => collect($m->to ?? [])->map(fn (array $a): string => $a['name'] ?: $a['email'])->take(3)->implode(', '),
                'preview' => $m->preview, 'received_at' => $m->received_at?->toIso8601String(),
                'is_read' => $m->is_read, 'is_flagged' => $m->is_flagged, 'is_answered' => $m->is_answered, 'has_attachments' => $m->has_attachments,
            ])->values()->all(),
            'cursor' => $more && $last ? base64_encode($last->received_at?->format('Y-m-d H:i:s').'|'.$last->id) : null,
        ]);
    }

    /** One mail, its HTML made safe (pictures from the internet only when asked), attachments and thread; opening it reads it. */
    public function show(Request $request, string $id): JsonResponse
    {
        $this->allow('mail.use');
        $data = $request->validate(['images' => ['sometimes', 'boolean'], 'read' => ['sometimes', 'boolean']]);
        $me = $this->me();
        $m = MailAccess::message($me, $id);
        $this->opened(collect([$m->mail_account_id]));
        $m->load(['folder:id,kind,name', 'account:id,email,display_name', 'attachments']);

        if (($data['read'] ?? true) && ! $m->is_read) {
            $this->setFlag(collect([$m]), 'is_read', true, $me);
            $m->is_read = true;
        }

        $inline = [];
        foreach ($m->attachments as $a) {
            if ($a->content_id && $a->state === 'STORED' && $a->stored_path && str_starts_with((string) $a->mime, 'image/') && ($a->stored_size ?? 0) < 2 * 1048576) {
                $inline[$a->content_id] = 'data:'.$a->mime.';base64,'.base64_encode((string) Storage::disk('local')->get($a->stored_path));
            }
        }
        if ($m->html_file && Storage::disk('local')->exists($m->html_file)) {
            $clean = MailHtml::clean((string) gzdecode((string) Storage::disk('local')->get($m->html_file)), $inline, (bool) ($data['images'] ?? false));
        } else {
            $text = (string) MailMessage::query()->whereKey($m->id)->value('text_body');
            $clean = ['html' => '<pre style="white-space:pre-wrap;font-family:inherit;margin:0">'.e($text).'</pre>', 'blocked' => 0];
        }

        $thread = MailMessage::query()->where('mail_account_id', $m->mail_account_id)->where('thread_key', $m->thread_key)->whereKeyNot($m->id)
            ->whereNull('hidden_at')->orderBy('received_at')->limit(30)->get(['id', 'from_name', 'from_email', 'subject', 'preview', 'received_at', 'is_read']);

        return ApiResponse::ok([
            'id' => $m->id, 'mailbox' => $m->account?->email, 'mail_account_id' => $m->mail_account_id, 'can_send' => MailAccess::canSend($me, $m->mail_account_id),
            'folder' => ['id' => $m->mail_folder_id, 'kind' => $m->folder?->kind, 'name' => $m->folder?->name],
            'subject' => $m->subject, 'from_name' => $m->from_name, 'from_email' => $m->from_email,
            'to' => $m->to ?? [], 'cc' => $m->cc ?? [], 'reply_to' => $m->reply_to ?? [],
            'sent_at' => $m->sent_at?->toIso8601String(), 'received_at' => $m->received_at?->toIso8601String(),
            'is_read' => $m->is_read, 'is_flagged' => $m->is_flagged, 'is_answered' => $m->is_answered,
            'html' => $clean['html'], 'blocked_images' => $clean['blocked'], 'truncated' => $m->body_truncated,
            'attachments' => $m->attachments->where('is_inline', false)->map(fn (MailAttachment $a): array => [
                'id' => $a->id, 'filename' => $a->filename, 'mime' => $a->mime, 'state' => $a->state,
                'size' => $a->stored_size ?? ($a->encoding === 'base64' ? intdiv($a->size * 3, 4) : $a->size),
            ])->values()->all(),
            'thread' => $thread->map(fn (MailMessage $t): array => ['id' => $t->id, 'from' => $t->from_name ?: $t->from_email, 'subject' => $t->subject,
                'preview' => $t->preview, 'received_at' => $t->received_at?->toIso8601String(), 'is_read' => $t->is_read])->values()->all(),
            'links' => MailRecords::linksOf($this->caller(), $m),
        ]);
    }

    /** Read / unread and follow-up flag on many mails at once. */
    public function flags(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['string'],
            'read' => ['sometimes', 'boolean'], 'flagged' => ['sometimes', 'boolean'],
        ]);
        $me = $this->me();
        $messages = $this->mine($me, $data['ids']);
        if (array_key_exists('read', $data)) {
            $this->setFlag($messages, 'is_read', (bool) $data['read'], $me);
        }
        if (array_key_exists('flagged', $data)) {
            $this->setFlag($messages, 'is_flagged', (bool) $data['flagged'], $me);
        }

        return ApiResponse::ok(['done' => $messages->count()]);
    }

    /**
     * Move mails to another folder of their own mailbox: `to` is a folder id or
     * a part — trash, junk, inbox, archive. From Deleted Items to trash is gone for good.
     */
    public function move(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['string'],
            'to' => ['required', 'string', 'max:40'],
        ]);
        $me = $this->me();
        $messages = $this->mine($me, $data['ids'])->load('folder:id,kind,path,mail_account_id');
        $touched = [];
        DB::transaction(function () use ($messages, $data, $me, &$touched): void {
            foreach ($messages as $m) {
                $source = $m->folder;
                $target = in_array($data['to'], ['trash', 'junk', 'inbox', 'archive'], true)
                    ? MailboxFolder::query()->where('mail_account_id', $m->mail_account_id)->where('kind', $data['to'])->orderBy('path')->first()
                    : MailboxFolder::query()->where('mail_account_id', $m->mail_account_id)->whereKey($data['to'])->first();
                $forGood = $data['to'] === 'trash' && $source?->kind === 'trash';
                if (! $forGood && $target === null) {
                    throw ValidationException::withMessages(['to' => __('mail.v.no_folder')]);
                }
                if (! $forGood && $target->id === $m->mail_folder_id) {
                    continue;
                }
                MailPendingAction::query()->create([
                    'company_id' => $m->company_id, 'mail_account_id' => $m->mail_account_id, 'mail_folder_id' => $m->mail_folder_id, 'mail_message_id' => $m->id,
                    'uid' => $m->uid, 'action' => $forGood ? 'DELETE' : 'MOVE', 'target_path' => $forGood ? null : $target->path, 'user_id' => $me,
                ]);
                $m->forceFill(['hidden_at' => now()])->save();
                $touched[$m->mail_folder_id] = $m->mail_account_id;
            }
        });
        FolderCounts::recount(array_keys($touched));
        $this->push(array_unique(array_values($touched)));

        return ApiResponse::ok(['done' => count($touched) > 0 ? $messages->count() : 0]);
    }

    /**
     * An attachment: from our disk, or — not kept (too big, or past its 90
     * days) — fetched from the server now and kept again. Shown in the
     * browser only for pictures and PDF; anything else is a download, so a
     * mailed HTML file never runs on our address.
     */
    public function attachment(Request $request, string $id, MessageStore $store): StreamedResponse
    {
        $this->allow('mail.use');
        $attachment = MailAttachment::query()->with('message')->findOrFail($id);
        MailAccess::message($this->me(), $attachment->mail_message_id);

        if ($attachment->state !== 'STORED' || ! $attachment->stored_path || ! Storage::disk('local')->exists($attachment->stored_path)) {
            $this->fetch($attachment, $store);
            $attachment->refresh();
            if ($attachment->state !== 'STORED') {
                throw ApiException::of(ErrorCode::DEPENDENCY_UNAVAILABLE, __('mail.v.attachment_failed'));
            }
        }
        $mime = (string) ($attachment->mime ?: 'application/octet-stream');
        $viewable = $request->boolean('inline') && preg_match('#^(image/(png|jpe?g|gif|webp)|application/pdf)$#', $mime) === 1;
        $name = $attachment->filename ?: 'attachment';
        $disposition = ($viewable ? 'inline' : 'attachment').'; filename="'.addcslashes(preg_replace('/[^\x20-\x7e]/', '_', $name) ?? 'attachment', '"\\').'"; filename*=UTF-8\'\''.rawurlencode($name);

        return Storage::disk('local')->response($attachment->stored_path, $name, [
            'Content-Type' => $viewable ? $mime : 'application/octet-stream',
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox; default-src \'none\'; img-src \'self\' data:; style-src \'unsafe-inline\'',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /** "Send/Receive All Folders": a sync of each of the person's mailboxes now. */
    public function refresh(): JsonResponse
    {
        $this->allow('mail.use');
        $queued = 0;
        foreach (MailAccount::query()->whereIn('id', MailAccess::accountIds($this->me()))->where('sync_enabled', true)->get() as $a) {
            if (in_array($a->sync_state, ['QUEUED', 'RUNNING'], true) && $a->updated_at?->gt(now()->subMinutes(20))) {
                continue;
            }
            $a->forceFill(['sync_state' => 'QUEUED', 'next_sync_at' => now()])->save();
            SyncMailbox::dispatch($a->id, $a->company_id);
            $queued++;
        }

        return ApiResponse::ok(['queued' => $queued]);
    }

    // ---- levels ----------------------------------------------------------

    public function storeLevel(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $me = $this->me();
        $data = $this->levelData($request, $me, null);
        $level = MailLevel::query()->create(['company_id' => $this->company(), 'user_id' => $me, 'name' => $data['name'], 'color' => $data['color'] ?? 'indigo',
            'sort' => $data['sort'] ?? ((int) MailLevel::query()->where('user_id', $me)->max('sort') + 10)]);
        $this->syncLevelAccounts($level, $data['account_ids'] ?? []);

        return ApiResponse::created(['id' => $level->id]);
    }

    public function updateLevel(Request $request, string $id): JsonResponse
    {
        $this->allow('mail.use');
        $me = $this->me();
        $level = MailLevel::query()->where('user_id', $me)->findOrFail($id);
        $data = $this->levelData($request, $me, $level);
        $level->fill(array_intersect_key($data, array_flip(['name', 'color', 'sort'])))->save();
        if (array_key_exists('account_ids', $data)) {
            $this->syncLevelAccounts($level, $data['account_ids']);
        }

        return ApiResponse::ok(['id' => $level->id]);
    }

    public function destroyLevel(string $id): JsonResponse
    {
        $this->allow('mail.use');
        MailLevel::query()->where('user_id', $this->me())->findOrFail($id)->delete();

        return ApiResponse::ok(['deleted' => true]);
    }

    // ---- helpers ---------------------------------------------------------

    /** @return array<string, mixed> */
    private function levelData(Request $request, string $me, ?MailLevel $level): array
    {
        $req = $level ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$req, 'string', 'max:60', Rule::unique('mail_levels', 'name')->where('user_id', $me)->ignore($level?->id)],
            'color' => ['sometimes', Rule::in(MailLevel::COLORS)],
            'sort' => ['sometimes', 'integer', 'between:0,10000'],
            'account_ids' => ['sometimes', 'array', 'max:500'],
            'account_ids.*' => ['string', Rule::in(MailAccess::accountIds($me)->all())],
        ]);
    }

    /** @param list<string> $accountIds */
    private function syncLevelAccounts(MailLevel $level, array $accountIds): void
    {
        $level->accounts()->sync(collect($accountIds)->unique()->mapWithKeys(fn (string $id): array => [$id => ['id' => (string) \Illuminate\Support\Str::ulid(), 'company_id' => $level->company_id]])->all());
    }

    /**
     * The folders a list reads: one folder (the person's), a level's Inboxes, or all their Inboxes.
     *
     * @param  Collection<int, string>  $ids
     * @return Collection<int, string>
     */
    private function scope(Collection $ids, ?string $folder, ?string $level, string $me): Collection
    {
        if ($folder) {
            $row = MailboxFolder::query()->whereKey($folder)->whereIn('mail_account_id', $ids)->first();
            if ($row === null) {
                throw ApiException::of(ErrorCode::RESOURCE_NOT_FOUND);
            }

            return collect([$row->id]);
        }
        $accounts = $ids;
        if ($level) {
            $row = MailLevel::query()->where('user_id', $me)->with('accounts:id')->findOrFail($level);
            $accounts = $row->accounts->pluck('id')->intersect($ids)->values();
        }

        return MailboxFolder::query()->whereIn('mail_account_id', $accounts)->where('kind', 'inbox')->pluck('id');
    }

    /** Words as typed, each a prefix ("purch inv" finds "purchase invoice"); Bangla works with the 'simple' configuration. */
    private function search(Builder $q, string $text): void
    {
        $terms = collect(preg_split('/\s+/u', trim($text)) ?: [])->map(fn (string $t): string => preg_replace('/[&|!():*\'"\\\\<>@]/u', '', $t) ?? '')->filter()->take(8);
        if ($terms->isEmpty()) {
            return;
        }
        $query = $terms->map(fn (string $t): string => $t.':*')->implode(' & ');
        $q->where(function (Builder $w) use ($query, $text): void {
            $w->whereRaw("search @@ to_tsquery('simple', ?)", [$query])
                ->orWhere('from_email', 'ilike', '%'.addcslashes(trim($text), '%_\\').'%');
        });
    }

    /**
     * The person's own mails among the ids (others are silently left out).
     *
     * @param  list<string>  $ids
     * @return Collection<int, MailMessage>
     */
    private function mine(string $me, array $ids): Collection
    {
        return MailMessage::query()->whereIn('id', $ids)->whereIn('mail_account_id', MailAccess::accountIds($me))->whereNull('hidden_at')->get();
    }

    /** @param Collection<int, MailMessage> $messages */
    private function setFlag(Collection $messages, string $column, bool $value, string $me): void
    {
        $changing = $messages->filter(fn (MailMessage $m): bool => (bool) $m->getAttribute($column) !== $value);
        if ($changing->isEmpty()) {
            return;
        }
        $action = $column === 'is_read' ? ($value ? 'SEEN' : 'UNSEEN') : ($value ? 'FLAG' : 'UNFLAG');
        $opposite = ['SEEN' => 'UNSEEN', 'UNSEEN' => 'SEEN', 'FLAG' => 'UNFLAG', 'UNFLAG' => 'FLAG'][$action];
        DB::transaction(function () use ($changing, $column, $value, $action, $opposite, $me): void {
            MailMessage::query()->whereIn('id', $changing->pluck('id'))->update([$column => $value, 'updated_at' => now()]);
            // A click undone before it reached the server cancels out.
            MailPendingAction::query()->whereIn('mail_message_id', $changing->pluck('id'))->where('action', $opposite)->delete();
            foreach ($changing as $m) {
                MailPendingAction::query()->create([
                    'company_id' => $m->company_id, 'mail_account_id' => $m->mail_account_id, 'mail_folder_id' => $m->mail_folder_id, 'mail_message_id' => $m->id,
                    'uid' => $m->uid, 'action' => $action, 'user_id' => $me,
                ]);
            }
        });
        FolderCounts::recount($changing->pluck('mail_folder_id')->unique());
        $this->push($changing->pluck('mail_account_id')->unique()->all());
    }

    /** @param list<string> $accountIds */
    private function push(array $accountIds): void
    {
        foreach ($accountIds as $accountId) {
            try {
                PushMailActions::dispatch($accountId, $this->company());
            } catch (Throwable) {
                // Still pending: the next sync run sends it.
            }
        }
    }

    /** Fetches one attachment from the server now (not kept on our disk). */
    private function fetch(MailAttachment $attachment, MessageStore $store): void
    {
        $message = $attachment->message;
        $account = MailAccount::query()->with('host')->findOrFail($message->mail_account_id);
        $folder = MailboxFolder::query()->findOrFail($message->mail_folder_id);
        $imap = new ImapConnection;
        try {
            $imap->open($account->host->incomingFor($account));
            $imap->command('EXAMINE '.$imap->quote($folder->path));
            $store->download($imap, $attachment);
        } catch (Throwable) {
            // Reported as not available below.
        } finally {
            $imap->close();
        }
    }

    /**
     * The person is looking at these mailboxes: sync them every minute
     * from now on (the dispatcher reads opened_at) and soon, not in ten.
     *
     * @param  Collection<int, string>  $ids
     */
    private function opened(Collection $ids): void
    {
        if ($ids->isEmpty()) {
            return;
        }
        MailAccount::query()->whereIn('id', $ids)->where(fn ($q) => $q->whereNull('opened_at')->orWhere('opened_at', '<', now()->subMinute()))
            ->update(['opened_at' => now()]);
        MailAccount::query()->whereIn('id', $ids)->where('next_sync_at', '>', now()->addMinute())->update(['next_sync_at' => now()->addMinute()]);
    }

    private function me(): string
    {
        return (string) $this->caller()->auditUserId();
    }

    private function company(): string
    {
        return app(TenantContext::class)->companyId();
    }
}
