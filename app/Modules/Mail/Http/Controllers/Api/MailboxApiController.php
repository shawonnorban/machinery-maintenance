<?php

declare(strict_types=1);

namespace App\Modules\Mail\Http\Controllers\Api;

use App\Modules\Mail\Jobs\PushMailActions;
use App\Modules\Mail\Jobs\SyncMailbox;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailAttachment;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailLevel;
use App\Modules\Mail\Models\MailLink;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Models\MailOutgoing;
use App\Modules\Mail\Models\MailPendingAction;
use App\Modules\Mail\Support\FolderCounts;
use App\Modules\Mail\Support\MailAccess;
use App\Modules\Mail\Support\MailBodies;
use App\Modules\Mail\Support\MailConnections;
use App\Modules\Mail\Support\MailHtml;
use App\Modules\Mail\Support\MailLevels;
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
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The mail screen (Mail, AnnotechERP 40, step 3; Outlook look, user
 * 2026-12-05): the person's own account — one each, set by the admin (user,
 * 2026-12-20) — its folders page by page with search, one mail made safe to
 * show, read / flag / move / delete (done here at once, taken to the server
 * on the mail queue), attachments (from our disk, or fetched from the server
 * when not kept), and the person's own levels: filters over the Inbox, by
 * rule and by hand.
 */
class MailboxApiController extends ApiController
{
    private const PAGE = 60;

    /** The folder tree: the person's account, its folders and counts, and their levels inside the Inbox. */
    public function workspace(): JsonResponse
    {
        $this->allow('mail.use');
        $me = $this->me();
        $ids = MailAccess::accountIds($me);
        $this->opened($ids);

        $accounts = MailAccount::query()->whereIn('id', $ids)->with(['folders' => fn ($q) => $q->orderBy('sort')->orderBy('path')])->orderBy('email')->get();
        $inbox = ['total' => 0, 'unread' => 0];
        $mailboxes = $accounts->map(function (MailAccount $a) use (&$inbox): array {
            foreach ($a->folders->where('kind', 'inbox') as $f) {
                $inbox['total'] += (int) $f->local_messages;
                $inbox['unread'] += (int) $f->local_unread;
            }

            return [
                'id' => $a->id, 'email' => $a->email, 'display_name' => $a->display_name,
                'status' => $a->status, 'sync_state' => $a->sync_state, 'last_sync_ok_at' => $a->last_sync_ok_at?->toIso8601String(),
                'folders' => $a->folders->map(fn (MailboxFolder $f): array => [
                    'id' => $f->id, 'name' => $f->name, 'kind' => $f->kind, 'selectable' => $f->selectable,
                    'depth' => $f->delimiter !== null ? substr_count($f->path, $f->delimiter) : 0,
                    'unread' => $f->local_unread, 'total' => $f->local_messages,
                ])->values()->all(),
            ];
        })->values();

        // Each level's own count: the Inbox mails it shows (they stay counted in the Inbox too).
        $inboxIds = $accounts->flatMap(fn (MailAccount $a) => $a->folders->where('kind', 'inbox')->pluck('id'))->all();
        $levels = MailLevel::query()->where('user_id', $me)->orderBy('sort')->orderBy('name')->get()->map(function (MailLevel $l) use ($inboxIds): array {
            $q = MailMessage::query()->whereIn('mail_folder_id', $inboxIds)->whereNull('hidden_at');
            MailLevels::filter($q, $l);
            $n = $q->toBase()->selectRaw('count(*) as total, coalesce(sum(case when is_read then 0 else 1 end), 0) as unread')->first();

            return ['id' => $l->id, 'name' => $l->name, 'color' => $l->color, 'sort' => $l->sort, 'rules' => MailLevels::rules($l),
                'total' => (int) ($n->total ?? 0), 'unread' => (int) ($n->unread ?? 0)];
        })->values();

        $outgoing = MailOutgoing::query()->where('user_id', $me)->whereIn('status', ['DRAFT', 'QUEUED', 'SENDING', 'FAILED'])
            ->selectRaw("sum(case when status = 'DRAFT' then 1 else 0 end) as drafts, sum(case when status <> 'DRAFT' then 1 else 0 end) as outbox, sum(case when status = 'FAILED' then 1 else 0 end) as failed")->first();

        return ApiResponse::ok([
            'me' => $me, 'mailboxes' => $mailboxes->all(), 'levels' => $levels->all(), 'inbox' => $inbox,
            'colors' => MailLevel::COLORS,
            // Step 6: what this person may join a mail to, and whether they may send one to AI Import.
            'link_types' => MailRecords::allowed($this->caller()), 'can_ai_import' => $this->caller()->can('aiimport.intake.manage'),
            'drafts' => (int) ($outgoing->drafts ?? 0), 'outbox' => (int) ($outgoing->outbox ?? 0), 'outbox_failed' => (int) ($outgoing->failed ?? 0),
        ]);
    }

    /**
     * A page of mails: the Inbox, a level (the Inbox mails it shows), or
     * another folder; optionally searched and filtered. Each Inbox row names
     * the levels it is in. Newest first; `cursor` continues after the last
     * row of the page before.
     */
    public function messages(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $data = $request->validate([
            'folder' => ['nullable', 'string'], 'level' => ['nullable', 'string'],
            'q' => ['nullable', 'string', 'max:200'], 'filter' => ['nullable', Rule::in(['unread', 'flagged', 'attachments'])],
            'cursor' => ['nullable', 'string', 'max:200'],
            'per' => ['nullable', 'integer', 'between:1,500'], // the browser bringing 12 months to the PC reads a folder 500 at a time
            'link' => ['nullable', 'string', 'max:80', 'regex:/^[a-z]{2,6}:.+$/'],
        ]);
        $me = $this->me();
        $ids = MailAccess::accountIds($me);
        $this->opened($ids);
        // Step 6: the mails joined to one record ("os:26NCL00001"), in every folder of one's mailboxes.
        $link = isset($data['link']) ? explode(':', (string) $data['link'], 2) : null;
        $folders = $link ? MailboxFolder::query()->whereIn('mail_account_id', $ids)->pluck('id') : $this->scope($ids, $data['folder'] ?? null, $data['level'] ?? null, $me);
        $level = $link ? null : ($data['level'] ?? null);

        $q = MailMessage::query()->whereIn('mail_folder_id', $folders)->whereNull('hidden_at');
        if ($link) {
            $q->whereExists(fn ($w) => $w->selectRaw('1')->from('mail_links as l')->whereColumn('l.mail_account_id', 'mail_messages.mail_account_id')
                ->whereRaw('l.message_key = '.self::messageKey('mail_messages'))
                ->where('l.type', $link[0])->where('l.ref', $link[1]));
        } elseif ($level) {
            MailLevels::filter($q, MailLevel::query()->where('user_id', $me)->findOrFail($level));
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
        $rows = $q->with(['account:id,email', 'folder:id,kind'])->orderByDesc('received_at')->orderByDesc('id')->limit(($per = (int) ($data['per'] ?? self::PAGE)) + 1)
            ->get(['id', 'mail_account_id', 'mail_folder_id', 'uid', 'message_id', 'subject', 'from_name', 'from_email', 'to', 'preview', 'received_at', 'is_read', 'is_flagged', 'is_answered', 'has_attachments', 'thread_key']);
        $more = $rows->count() > $per;
        $rows = $rows->take($per);
        $last = $rows->last();
        $mine = MailLevel::query()->where('user_id', $me)->get();
        $byHand = DB::table('mail_level_messages')->whereIn('mail_account_id', $ids)->whereIn('message_key', $rows->map(fn (MailMessage $m): string => MailLink::keyOf($m)))
            ->get(['message_key', 'mail_level_id'])->groupBy('message_key')->map(fn ($g) => $g->pluck('mail_level_id')->all())->all();

        return ApiResponse::ok([
            'rows' => $rows->map(fn (MailMessage $m): array => [
                'levels' => $m->folder?->kind === 'inbox' ? MailLevels::of($m, $mine, $byHand) : [],
                'id' => $m->id, 'mailbox' => $m->account?->email, 'folder_kind' => $m->folder?->kind,
                'subject' => $m->subject, 'from_name' => $m->from_name, 'from_email' => $m->from_email,
                'to' => collect($m->to ?? [])->map(fn (array $a): string => $a['name'] ?: $a['email'])->take(3)->implode(', '),
                'preview' => $m->preview, 'received_at' => $m->received_at?->toIso8601String(),
                'is_read' => $m->is_read, 'is_flagged' => $m->is_flagged, 'is_answered' => $m->is_answered, 'has_attachments' => $m->has_attachments,
            ])->values()->all(),
            'cursor' => $more && $last ? base64_encode($last->received_at?->format('Y-m-d H:i:s').'|'.$last->id) : null,
        ]);
    }

    /**
     * One mail, its HTML made safe (pictures from the internet only when
     * asked), attachments and thread; opening it reads it. The text comes
     * from our disk or, under LIST, from the mail server now (MailBodies).
     * `body=0` answers everything but the text — the browser shows the copy
     * it keeps on the PC and asks only for what may have changed.
     */
    public function show(Request $request, string $id, MailBodies $bodies): JsonResponse
    {
        $this->allow('mail.use');
        $data = $request->validate(['images' => ['sometimes', 'boolean'], 'read' => ['sometimes', 'boolean'], 'body' => ['sometimes', 'boolean']]);
        $me = $this->me();
        $m = MailAccess::message($me, $id);
        $this->opened(collect([$m->mail_account_id]));
        $m->load(['folder:id,kind,name', 'account:id,email,display_name', 'attachments']);

        $content = null;
        if ($data['body'] ?? true) {
            $content = $bodies->contents(collect([$m]))[$m->id] ?? null;
            if ($content === null) {
                throw ApiException::of(ErrorCode::DEPENDENCY_UNAVAILABLE, __('mail.v.body_failed'));
            }
        }
        if (($data['read'] ?? true) && ! $m->is_read) {
            $this->setFlag(collect([$m]), 'is_read', true, $me);
            $m->is_read = true;
        }

        return ApiResponse::ok($this->present($m, $content, (bool) ($data['images'] ?? false), $me));
    }

    /**
     * Many mails' text at once, for the browser to keep on the PC (user,
     * 2026-12-21: 12 months there): one connection to the mail server for
     * them all. Nothing is marked read; a mail the server could not give now
     * is left out, to be asked for again later.
     */
    public function bodies(Request $request, MailBodies $bodies): JsonResponse
    {
        $this->allow('mail.use');
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:25'], 'ids.*' => ['string']]);
        $me = $this->me();
        $messages = $this->mine($me, $data['ids'])->load(['folder:id,kind,name', 'account:id,email,display_name', 'attachments']);
        $contents = $bodies->contents($messages);

        return ApiResponse::ok($messages->filter(fn (MailMessage $m): bool => isset($contents[$m->id]))
            ->map(fn (MailMessage $m): array => $this->present($m, $contents[$m->id], false, $me))->values()->all());
    }

    /**
     * A mail as the screen shows it.
     *
     * @param  array{html: ?string, text: string, truncated: bool, inline: array<string, string>}|null  $content
     * @return array<string, mixed>
     */
    private function present(MailMessage $m, ?array $content, bool $images, string $me): array
    {
        // Pictures this person always lets in from this sender or their domain (plan §4.3).
        $trusted = self::trustedSender($me, (string) $m->from_email);
        $clean = null;
        if ($content !== null) {
            $clean = $content['html'] !== null && $content['html'] !== ''
                ? MailHtml::clean($content['html'], $content['inline'], $images || $trusted !== null)
                : ['html' => '<pre style="white-space:pre-wrap;font-family:inherit;margin:0">'.e($content['text']).'</pre>', 'blocked' => 0];
        }
        $thread = MailMessage::query()->where('mail_account_id', $m->mail_account_id)->where('thread_key', $m->thread_key)->whereKeyNot($m->id)
            ->whereNull('hidden_at')->orderBy('received_at')->limit(30)->get(['id', 'from_name', 'from_email', 'subject', 'preview', 'received_at', 'is_read']);

        return [
            'id' => $m->id, 'mailbox' => $m->account?->email, 'mail_account_id' => $m->mail_account_id, 'can_send' => true,
            'folder' => ['id' => $m->mail_folder_id, 'kind' => $m->folder?->kind, 'name' => $m->folder?->name],
            'subject' => $m->subject, 'from_name' => $m->from_name, 'from_email' => $m->from_email,
            'to' => $m->to ?? [], 'cc' => $m->cc ?? [], 'reply_to' => $m->reply_to ?? [],
            'sent_at' => $m->sent_at?->toIso8601String(), 'received_at' => $m->received_at?->toIso8601String(),
            'is_read' => $m->is_read, 'is_flagged' => $m->is_flagged, 'is_answered' => $m->is_answered,
            'has_body' => $clean !== null, 'html' => $clean['html'] ?? null, 'blocked_images' => $clean['blocked'] ?? 0,
            'truncated' => $content['truncated'] ?? (bool) $m->body_truncated,
            'attachments' => $m->attachments->where('is_inline', false)->map(fn (MailAttachment $a): array => [
                'id' => $a->id, 'filename' => $a->filename, 'mime' => $a->mime, 'state' => $a->state,
                'size' => $a->stored_size ?? ($a->encoding === 'base64' ? intdiv($a->size * 3, 4) : $a->size),
            ])->values()->all(),
            'thread' => $thread->map(fn (MailMessage $t): array => ['id' => $t->id, 'from' => $t->from_name ?: $t->from_email, 'subject' => $t->subject,
                'preview' => $t->preview, 'received_at' => $t->received_at?->toIso8601String(), 'is_read' => $t->is_read])->values()->all(),
            'links' => MailRecords::linksOf($this->caller(), $m),
            'pictures_from' => $trusted ? (str_starts_with($trusted, '@') ? 'domain' : 'sender') : null,
        ];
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
            // Under LIST the file only passes through: gone from our disk once it has been sent (it stays on the person's PC).
            if (MailAccount::query()->with('host')->find($attachment->message->mail_account_id)?->host?->keepsList()) {
                $passing = $attachment;
                app()->terminating(static function () use ($passing): void {
                    Storage::disk('local')->delete((string) $passing->stored_path);
                    $passing->forceFill(['state' => 'REMOTE', 'stored_path' => null, 'stored_size' => null, 'stored_at' => null])->save();
                });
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
            'rules' => $data['rules'] ?? [], 'sort' => $data['sort'] ?? ((int) MailLevel::query()->where('user_id', $me)->max('sort') + 10)]);

        return ApiResponse::created(['id' => $level->id]);
    }

    public function updateLevel(Request $request, string $id): JsonResponse
    {
        $this->allow('mail.use');
        $me = $this->me();
        $level = MailLevel::query()->where('user_id', $me)->findOrFail($id);
        $data = $this->levelData($request, $me, $level);
        $level->fill(array_intersect_key($data, array_flip(['name', 'color', 'sort', 'rules'])))->save();

        return ApiResponse::ok(['id' => $level->id]);
    }

    /** The level goes; its mails were in the Inbox all along. */
    public function destroyLevel(string $id): JsonResponse
    {
        $this->allow('mail.use');
        MailLevel::query()->where('user_id', $this->me())->findOrFail($id)->delete();

        return ApiResponse::ok(['deleted' => true]);
    }

    /**
     * Adds Inbox mails to a level by hand, or (`remove`) takes back what was
     * added by hand — a mail its rules match stays. Nothing moves on the
     * mail server.
     */
    public function place(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['string'],
            'level' => ['required', 'string'], 'remove' => ['sometimes', 'boolean'],
        ]);
        $me = $this->me();
        $level = MailLevel::query()->where('user_id', $me)->findOrFail($data['level']);
        $messages = $this->mine($me, $data['ids'])->load('folder:id,kind');
        if ($messages->contains(fn (MailMessage $m): bool => $m->folder?->kind !== 'inbox')) {
            throw ValidationException::withMessages(['ids' => __('mail.v.level_inbox_only')]);
        }
        foreach ($messages->groupBy('mail_account_id') as $account => $mails) {
            $keys = $mails->map(fn (MailMessage $m): string => MailLink::keyOf($m))->unique()->values();
            if ($data['remove'] ?? false) {
                DB::table('mail_level_messages')->where('mail_level_id', $level->id)->where('mail_account_id', $account)->whereIn('message_key', $keys)->delete();

                continue;
            }
            DB::table('mail_level_messages')->insertOrIgnore($keys->map(fn (string $key): array => [
                'id' => strtolower((string) Str::ulid()), 'company_id' => $level->company_id, 'mail_level_id' => $level->id, 'mail_account_id' => $account,
                'message_key' => $key, 'created_at' => now(), 'updated_at' => now(),
            ])->all());
        }

        return ApiResponse::ok(['done' => $messages->count()]);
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
            'rules' => ['sometimes', 'array', 'max:20'],
            'rules.*.field' => ['required', Rule::in(MailLevels::FIELDS)],
            'rules.*.value' => ['required', 'string', 'min:2', 'max:200'],
        ]);
    }

    /** A mail's key in SQL, as MailLink::keyOf: its Message-ID, or its place for a mail without one. */
    private static function messageKey(string $table): string
    {
        return "coalesce({$table}.message_id, 'uid:' || {$table}.mail_folder_id || ':' || {$table}.uid)";
    }

    /**
     * The folders a list reads: one of the person's own, or their Inbox (a level is inside it).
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
        if ($level) {
            MailLevel::query()->where('user_id', $me)->findOrFail($level);
        }

        return MailboxFolder::query()->whereIn('mail_account_id', $ids)->where('kind', 'inbox')->pluck('id');
    }

    /** "Always show pictures": from this address, or (`domain`) from anyone at its domain. */
    public function trustSender(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'domain' => ['sometimes', 'boolean']]);
        $email = strtolower(trim($data['email']));
        $sender = ($data['domain'] ?? false) ? '@'.substr((string) strrchr($email, '@'), 1) : $email;
        DB::table('mail_picture_senders')->insertOrIgnore(['id' => strtolower((string) Str::ulid()), 'company_id' => $this->company(), 'user_id' => $this->me(),
            'sender' => $sender, 'created_at' => now(), 'updated_at' => now()]);

        return ApiResponse::ok(['sender' => $sender]);
    }

    /** Pictures held back again for this sender (and their domain). */
    public function untrustSender(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $email = strtolower(trim((string) $request->validate(['email' => ['required', 'email', 'max:255']])['email']));
        DB::table('mail_picture_senders')->where('user_id', $this->me())->whereIn('sender', [$email, '@'.substr((string) strrchr($email, '@'), 1)])->delete();

        return ApiResponse::ok(['done' => true]);
    }

    /** The person's own entry that lets this sender's pictures in, if any. */
    private static function trustedSender(string $me, string $from): ?string
    {
        $from = strtolower(trim($from));
        if ($from === '' || ! str_contains($from, '@')) {
            return null;
        }

        return DB::table('mail_picture_senders')->where('user_id', $me)->whereIn('sender', [$from, '@'.substr((string) strrchr($from, '@'), 1)])->orderByRaw("left(sender, 1) = '@'")->value('sender');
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
                ->orWhere('from_email', 'ilike', '%'.addcslashes(trim($text), '%_\\').'%')
                // An attachment's name finds its mail too ("PO 4512.pdf").
                ->orWhereExists(fn ($a) => $a->selectRaw('1')->from('mail_attachments as at')->whereColumn('at.mail_message_id', 'mail_messages.id')
                    ->where('at.is_inline', false)->where('at.filename', 'ilike', '%'.addcslashes(trim($text), '%_\\').'%'));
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
        $imap = MailConnections::for($account);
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
