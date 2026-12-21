<?php

declare(strict_types=1);

namespace App\Modules\Mail\Http\Controllers\Api;

use App\Modules\Mail\Jobs\SendMail;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailAttachment;
use App\Modules\Mail\Models\MailContact;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Models\MailOutgoing;
use App\Modules\Mail\Models\MailSignature;
use App\Modules\Mail\Models\MailUpload;
use App\Modules\Mail\Support\MailAccess;
use App\Modules\Mail\Support\MailBodies;
use App\Modules\Mail\Support\MailHtml;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiException;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Http\Api\ErrorCode;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Writing mail (Mail, AnnotechERP 40, step 4): what Reply, Reply All,
 * Forward and New start with; drafts saved as they are written; Send (the
 * mail queue does the sending); the person's drafts and Outbox; files
 * attached; addresses suggested while typed; the person's own address book
 * and signatures. Sending only from one's own account.
 */
class ComposeApiController extends ApiController
{
    private const MAX_RECIPIENTS = 100;

    /** What a new mail, reply or forward starts with. */
    public function start(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $data = $request->validate(['mode' => ['required', Rule::in(MailOutgoing::MODES)], 'message' => ['nullable', 'string'], 'from' => ['nullable', 'string']]);
        $me = $this->me();
        $sendable = $this->sendable($me);
        if ($sendable->isEmpty()) {
            throw ApiException::of(ErrorCode::FORBIDDEN, __('mail.send.none'));
        }
        $accounts = MailAccount::query()->whereIn('id', $sendable)->orderBy('email')->get(['id', 'email', 'display_name']);
        $mode = $data['mode'];
        $out = ['mode' => $mode, 'source_message_id' => null, 'to' => [], 'cc' => [], 'subject' => '', 'quote_html' => '', 'forward_attachments' => [],
            'in_reply_to' => null, 'references' => null,
            'accounts' => $accounts->map(fn (MailAccount $a): array => ['id' => $a->id, 'email' => $a->email, 'display_name' => $a->display_name])->values()->all()];
        $from = $sendable->contains($data['from'] ?? '') ? $data['from'] : $sendable->first();

        if ($mode !== 'NEW') {
            if (empty($data['message'])) {
                throw ValidationException::withMessages(['message' => __('validation.required', ['attribute' => 'message'])]);
            }
            $m = MailAccess::message($me, $data['message']);
            $m->load('attachments');
            if ($sendable->contains($m->mail_account_id)) {
                $from = $m->mail_account_id;
            }
            $own = MailAccount::query()->whereIn('id', MailAccess::accountIds($me))->pluck('email')->map(fn ($e) => strtolower($e))->all();
            $sender = ($m->reply_to ?: []) !== [] ? $m->reply_to : [['name' => $m->from_name, 'email' => (string) $m->from_email]];
            $strip = fn (array $list): array => array_values(array_filter($list, fn (array $a): bool => ! in_array(strtolower((string) $a['email']), $own, true)));
            if ($mode === 'REPLY') {
                $out['to'] = $sender;
            } elseif ($mode === 'REPLY_ALL') {
                $out['to'] = $this->unique([...$sender, ...$strip($m->to ?? [])]);
                $out['cc'] = $strip($m->cc ?? []);
            } else {
                $out['forward_attachments'] = $m->attachments->where('is_inline', false)->map(fn (MailAttachment $a): array => [
                    'id' => $a->id, 'filename' => $a->filename, 'size' => $a->stored_size ?? ($a->encoding === 'base64' ? intdiv($a->size * 3, 4) : $a->size),
                ])->values()->all();
            }
            $prefix = $mode === 'FORWARD' ? 'FW: ' : 'RE: ';
            $subject = (string) $m->subject;
            $out['subject'] = preg_match('/^(re|fw|fwd)\s*:/i', $subject) ? $prefix.preg_replace('/^(re|fw|fwd)\s*:\s*/i', '', $subject) : $prefix.$subject;
            $out['source_message_id'] = $m->id;
            $out['quote_html'] = $this->quote($m);
            if ($mode !== 'FORWARD') {
                $out['in_reply_to'] = $m->message_id;
                $out['references'] = trim(((string) $m->references).' '.((string) $m->message_id)) ?: null;
            }
        }
        $out['mail_account_id'] = $from;
        $signature = MailSignature::query()->where('user_id', $me)->where($mode === 'NEW' ? 'for_new' : 'for_reply', true)->value('html');
        $out['signature_html'] = $signature ? self::noStyle(MailHtml::clean($signature, [], true)['html']) : '';

        return ApiResponse::ok($out);
    }

    /** The person's drafts (and failed sends) or Outbox (waiting, sending, failed). */
    public function index(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $box = $request->validate(['box' => ['required', Rule::in(['drafts', 'outbox'])]])['box'];
        $rows = MailOutgoing::query()->where('user_id', $this->me())
            ->whereIn('status', $box === 'drafts' ? ['DRAFT'] : ['QUEUED', 'SENDING', 'FAILED'])
            ->with('account:id,email')->latest('updated_at')->limit(200)->get();

        return ApiResponse::ok($rows->map(fn (MailOutgoing $o): array => [
            'id' => $o->id, 'status' => $o->status, 'mode' => $o->mode, 'subject' => $o->subject, 'mailbox' => $o->account?->email,
            'to' => collect($o->to ?? [])->map(fn (array $a): string => $a['name'] ?: $a['email'])->implode(', '),
            'updated_at' => $o->updated_at?->toIso8601String(), 'attempts' => $o->attempts, 'last_error' => $o->last_error,
            'next_attempt_at' => $o->next_attempt_at?->toIso8601String(),
        ])->values()->all());
    }

    /** One draft or failed mail, to go on writing it. */
    public function show(string $id): JsonResponse
    {
        $this->allow('mail.use');

        return ApiResponse::ok($this->present($this->own($id)));
    }

    /** Saves a draft (new or the same one again). */
    public function save(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $out = $this->store($request, 'DRAFT');

        return ApiResponse::ok($this->present($out));
    }

    /** Send: the draft is saved as it stands and goes on the mail queue. */
    public function send(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $out = $this->store($request, 'QUEUED');
        SendMail::dispatch($out->id, $out->company_id);

        return ApiResponse::ok($this->present($out->fresh()));
    }

    public function destroy(string $id): JsonResponse
    {
        $this->allow('mail.use');
        $out = $this->own($id);
        if (! in_array($out->status, ['DRAFT', 'FAILED'], true)) {
            throw ValidationException::withMessages(['id' => __('mail.send.not_draft')]);
        }
        $out->delete();

        return ApiResponse::ok(['deleted' => true]);
    }

    /** A file attached while writing, streamed to disk (up to 150 MB). */
    public function upload(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $request->validate(['file' => ['required', 'file', 'max:153600']]);
        $file = $request->file('file');
        $id = (string) Str::ulid();
        $path = $file->storeAs('mail/'.$this->company().'/up/'.now()->format('Y/m'), $id, 'local');
        $upload = new MailUpload;
        $upload->forceFill([
            'id' => $id, 'company_id' => $this->company(), 'user_id' => $this->me(), 'filename' => mb_substr($file->getClientOriginalName() ?: 'file', 0, 255),
            'mime' => mb_substr((string) $file->getClientMimeType(), 0, 160), 'size' => (int) $file->getSize(), 'path' => (string) $path,
        ])->save();

        return ApiResponse::created(['id' => $upload->id, 'filename' => $upload->filename, 'size' => $upload->size, 'mime' => $upload->mime]);
    }

    public function dropUpload(string $id): JsonResponse
    {
        $this->allow('mail.use');
        $upload = MailUpload::query()->where('user_id', $this->me())->findOrFail($id);
        $inUse = MailOutgoing::query()->whereIn('status', ['QUEUED', 'SENDING', 'SENT'])->whereJsonContains('upload_ids', $upload->id)->exists();
        if (! $inUse) {
            Storage::disk('local')->delete($upload->path);
            $upload->delete();
        }

        return ApiResponse::ok(['deleted' => ! $inUse]);
    }

    /** Addresses for the To / Cc / Bcc boxes: one's address book, the company's people, and who one's mailboxes have mailed with. */
    public function suggest(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $q = trim((string) $request->validate(['q' => ['required', 'string', 'max:100']])['q']);
        $like = '%'.addcslashes($q, '%_\\').'%';
        $me = $this->me();
        $out = collect();
        foreach (MailContact::query()->where('user_id', $me)->where(fn ($w) => $w->where('email', 'ilike', $like)->orWhere('name', 'ilike', $like))->limit(8)->get() as $c) {
            $out->push(['name' => $c->name, 'email' => strtolower($c->email), 'source' => 'contact']);
        }
        $people = DB::table('users as u')->join('company_users as cu', 'cu.user_id', '=', 'u.id')->where('cu.company_id', $this->company())->where('cu.status', 'ACTIVE')
            ->where(fn ($w) => $w->where('u.email', 'ilike', $like)->orWhere('u.name', 'ilike', $like))->limit(8)->get(['u.name', 'u.email']);
        foreach ($people as $p) {
            $out->push(['name' => $p->name, 'email' => strtolower((string) $p->email), 'source' => 'company']);
        }
        $seen = MailMessage::query()->whereIn('mail_account_id', MailAccess::accountIds($me))->whereNotNull('from_email')
            ->where(fn ($w) => $w->where('from_email', 'ilike', $like)->orWhere('from_name', 'ilike', $like))
            ->select(['from_name', 'from_email'])->distinct()->limit(8)->get();
        foreach ($seen as $s) {
            $out->push(['name' => $s->from_name, 'email' => strtolower((string) $s->from_email), 'source' => 'mail']);
        }

        return ApiResponse::ok($out->unique('email')->take(10)->values()->all());
    }

    // ---- address book ----------------------------------------------------

    public function contacts(): JsonResponse
    {
        $this->allow('mail.use');

        return ApiResponse::ok(MailContact::query()->where('user_id', $this->me())->orderBy('name')->orderBy('email')
            ->get(['id', 'name', 'email', 'organisation', 'phone', 'notes'])->all());
    }

    public function saveContact(Request $request, ?string $id = null): JsonResponse
    {
        $this->allow('mail.use');
        $me = $this->me();
        $row = $id ? MailContact::query()->where('user_id', $me)->findOrFail($id) : null;
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'email' => [$row ? 'sometimes' : 'required', 'email', 'max:255', Rule::unique('mail_contacts', 'email')->where('user_id', $me)->ignore($row?->id)],
            'organisation' => ['nullable', 'string', 'max:255'], 'phone' => ['nullable', 'string', 'max:40'], 'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if (isset($data['email'])) {
            $data['email'] = strtolower($data['email']);
        }
        $row ??= new MailContact(['company_id' => $this->company(), 'user_id' => $me]);
        $row->fill($data)->save();

        return ApiResponse::ok(['id' => $row->id], [], $id ? 200 : 201);
    }

    public function dropContact(string $id): JsonResponse
    {
        $this->allow('mail.use');
        MailContact::query()->where('user_id', $this->me())->findOrFail($id)->delete();

        return ApiResponse::ok(['deleted' => true]);
    }

    // ---- signatures ------------------------------------------------------

    public function signatures(): JsonResponse
    {
        $this->allow('mail.use');

        return ApiResponse::ok(MailSignature::query()->where('user_id', $this->me())->orderBy('name')->get(['id', 'name', 'html', 'for_new', 'for_reply'])->all());
    }

    public function saveSignature(Request $request, ?string $id = null): JsonResponse
    {
        $this->allow('mail.use');
        $me = $this->me();
        $row = $id ? MailSignature::query()->where('user_id', $me)->findOrFail($id) : null;
        $data = $request->validate([
            'name' => [$row ? 'sometimes' : 'required', 'string', 'max:60', Rule::unique('mail_signatures', 'name')->where('user_id', $me)->ignore($row?->id)],
            'html' => [$row ? 'sometimes' : 'required', 'string', 'max:600000'], // a logo or a photo goes in as a data: URI (mail-editor.jsx)
            'for_new' => ['sometimes', 'boolean'], 'for_reply' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['html'])) {
            $data['html'] = MailHtml::clean($data['html'], [], true)['html'];
        }
        DB::transaction(function () use (&$row, $data, $me): void {
            // One signature for new mail, one for replies: choosing one takes it from the other.
            foreach (['for_new', 'for_reply'] as $use) {
                if (! empty($data[$use])) {
                    MailSignature::query()->where('user_id', $me)->when($row, fn ($q) => $q->whereKeyNot($row->id))->update([$use => false]);
                }
            }
            $row ??= new MailSignature(['company_id' => $this->company(), 'user_id' => $me]);
            $row->fill($data)->save();
        });

        return ApiResponse::ok(['id' => $row->id], [], $id ? 200 : 201);
    }

    public function dropSignature(string $id): JsonResponse
    {
        $this->allow('mail.use');
        MailSignature::query()->where('user_id', $this->me())->findOrFail($id)->delete();

        return ApiResponse::ok(['deleted' => true]);
    }

    // ---- helpers ---------------------------------------------------------

    /** Saves the request into the person's own draft (a new one without an id), as DRAFT or QUEUED. */
    private function store(Request $request, string $status): MailOutgoing
    {
        $me = $this->me();
        $sending = $status === 'QUEUED';
        $addr = fn (string $field): array => [
            $field => [$sending && $field === 'to' ? 'required' : 'nullable', 'array', 'max:'.self::MAX_RECIPIENTS, ...($sending && $field === 'to' ? ['min:1'] : [])],
            "{$field}.*.email" => ['required', 'email', 'max:255'], "{$field}.*.name" => ['nullable', 'string', 'max:255'],
        ];
        $data = $request->validate([
            'id' => ['nullable', 'string'],
            'mail_account_id' => ['required', 'string', Rule::in($this->sendable($me)->all())],
            'mode' => ['required', Rule::in(MailOutgoing::MODES)],
            'source_message_id' => ['nullable', 'string'],
            ...$addr('to'), ...$addr('cc'), ...$addr('bcc'),
            'subject' => ['nullable', 'string', 'max:998'],
            'html' => ['nullable', 'string', 'max:5000000'],
            'upload_ids' => ['nullable', 'array', 'max:50'], 'upload_ids.*' => ['string'],
            'forward_attachment_ids' => ['nullable', 'array', 'max:50'], 'forward_attachment_ids.*' => ['string'],
            'in_reply_to' => ['nullable', 'string', 'max:500'], 'references' => ['nullable', 'string', 'max:20000'],
        ], ['mail_account_id.in' => __('mail.send.not_allowed')]);

        $total = count($data['to'] ?? []) + count($data['cc'] ?? []) + count($data['bcc'] ?? []);
        if ($total > self::MAX_RECIPIENTS) {
            throw ValidationException::withMessages(['to' => __('mail.send.too_many', ['n' => self::MAX_RECIPIENTS])]);
        }
        $source = null;
        if (! empty($data['source_message_id'])) {
            $source = MailAccess::message($me, $data['source_message_id']);
        }
        // A reply written offline (step 5) was started in the browser, without the thread headers: they come from the mail answered.
        if ($source !== null && $data['mode'] !== 'FORWARD' && empty($data['in_reply_to'])) {
            $data['in_reply_to'] = $source->message_id;
            $data['references'] = trim(((string) $source->references).' '.((string) $source->message_id)) ?: null;
        }
        $uploads = MailUpload::query()->where('user_id', $me)->whereIn('id', $data['upload_ids'] ?? [])->pluck('id')->all();
        $forward = $source ? MailAttachment::query()->where('mail_message_id', $source->id)->whereIn('id', $data['forward_attachment_ids'] ?? [])->pluck('id')->all() : [];

        $out = ! empty($data['id']) ? $this->own($data['id']) : null;
        if ($out !== null && ! in_array($out->status, ['DRAFT', 'FAILED'], true)) {
            throw ValidationException::withMessages(['id' => __('mail.send.not_draft')]);
        }
        $out ??= new MailOutgoing(['company_id' => $this->company(), 'user_id' => $me]);
        $out->fill([
            'mail_account_id' => $data['mail_account_id'], 'mode' => $data['mode'], 'source_message_id' => $source?->id,
            'to' => $this->unique($data['to'] ?? []), 'cc' => $this->unique($data['cc'] ?? []), 'bcc' => $this->unique($data['bcc'] ?? []),
            'subject' => $data['subject'] ?? null, 'html' => $data['html'] ?? null, 'upload_ids' => $uploads, 'forward_attachment_ids' => $forward,
            'in_reply_to' => $data['in_reply_to'] ?? null, 'references' => $data['references'] ?? null,
            'status' => $status, ...($sending ? ['attempts' => 0, 'last_error' => null, 'next_attempt_at' => null] : []),
        ])->save();

        return $out;
    }

    /** @return array<string, mixed> */
    private function present(MailOutgoing $o): array
    {
        $uploads = MailUpload::query()->whereIn('id', $o->upload_ids ?? [])->get(['id', 'filename', 'size', 'mime']);
        $forward = MailAttachment::query()->whereIn('id', $o->forward_attachment_ids ?? [])->get(['id', 'filename', 'size', 'stored_size', 'encoding']);

        return [
            'id' => $o->id, 'status' => $o->status, 'mode' => $o->mode, 'mail_account_id' => $o->mail_account_id, 'source_message_id' => $o->source_message_id,
            'to' => $o->to ?? [], 'cc' => $o->cc ?? [], 'bcc' => $o->bcc ?? [], 'subject' => $o->subject, 'html' => $o->html,
            'uploads' => $uploads->map(fn (MailUpload $u): array => ['id' => $u->id, 'filename' => $u->filename, 'size' => $u->size])->values()->all(),
            'forward_attachments' => $forward->map(fn (MailAttachment $a): array => ['id' => $a->id, 'filename' => $a->filename,
                'size' => $a->stored_size ?? ($a->encoding === 'base64' ? intdiv($a->size * 3, 4) : $a->size)])->values()->all(),
            'in_reply_to' => $o->in_reply_to, 'references' => $o->references, 'last_error' => $o->last_error, 'attempts' => $o->attempts,
            'updated_at' => $o->updated_at?->toIso8601String(),
        ];
    }

    /** The original below a reply or forward, Outlook's way: who, when, to whom, about what — then the mail. */
    private function quote(MailMessage $m): string
    {
        // From our disk, or (LIST) from the mail server now; not there just now, the quote carries what the list has.
        $content = app(MailBodies::class)->contents(collect([$m->loadMissing('attachments')]))[$m->id] ?? ['html' => null, 'text' => (string) $m->preview, 'inline' => []];
        $html = $content['html'] !== null && $content['html'] !== ''
            ? MailHtml::clean($content['html'], $content['inline'])['html']
            : '<pre style="white-space:pre-wrap;font-family:inherit">'.e($content['text']).'</pre>';
        $people = fn (?array $list): string => e(collect($list ?? [])->map(fn (array $a): string => $a['name'] ? "{$a['name']} <{$a['email']}>" : $a['email'])->implode('; '));
        $from = e($m->from_name ? "{$m->from_name} <{$m->from_email}>" : (string) $m->from_email);
        $when = e((string) ($m->sent_at ?? $m->received_at)?->timezone('Asia/Dhaka')->format('l, j F Y g:i A'));

        return '<hr style="border:none;border-top:1px solid #cbd5e1;margin:16px 0 8px">'
            .'<div style="font-size:13px;color:#334155"><b>'.e(__('mail.app.from')).':</b> '.$from.'<br><b>'.e(__('mail.app.sent')).':</b> '.$when
            .'<br><b>'.e(__('mail.app.to')).':</b> '.$people($m->to).(($m->cc ?? []) !== [] ? '<br><b>Cc:</b> '.$people($m->cc) : '')
            .'<br><b>Subject:</b> '.e((string) $m->subject).'</div><br>'.self::noStyle($html);
    }

    /**
     * The editor sits in the app's own page, not a frame: a mail's <style>
     * there would restyle the whole screen, so the quote keeps inline styles only.
     */
    private static function noStyle(string $html): string
    {
        return preg_replace('#<style\b[^>]*>.*?</style>#is', '', $html) ?? $html;
    }

    /**
     * @param  list<array{name?: ?string, email: string}>  $list
     * @return list<array{name: ?string, email: string}>
     */
    private function unique(array $list): array
    {
        return collect($list)->map(fn (array $a): array => ['name' => isset($a['name']) && $a['name'] !== '' ? (string) $a['name'] : null, 'email' => strtolower(trim((string) $a['email']))])
            ->unique('email')->values()->all();
    }

    /** @return Collection<int, string> the person's own account (one, or none) */
    private function sendable(string $me): Collection
    {
        return MailAccess::accountIds($me);
    }

    private function own(string $id): MailOutgoing
    {
        return MailOutgoing::query()->where('user_id', $this->me())->findOrFail($id);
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
