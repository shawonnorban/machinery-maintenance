<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use App\Modules\AiImport\Models\IntakeFile;
use App\Modules\Api\Support\ApiCaller;
use App\Modules\Chat\Support\ChatRecords;
use App\Modules\Mail\Models\MailLink;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Merchandise\Models\Buyer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The records a mail can be joined to (Mail, AnnotechERP 40, step 6): the
 * Chat's `#` records — Order Summary jobs, Pre-Budgets, requisitions, dev
 * samples, export statements, each behind its own permission and row scope
 * (ChatRecords) — and buyers. Plus "ai", the AI Import row a mail was sent
 * to, which only "AI Import" makes.
 */
final class MailRecords
{
    public const BUYER_PERMISSIONS = ['ordersummary.view', 'merchandise.master.view'];

    /** @return list<string> the kinds this person may join a mail to */
    public static function allowed(ApiCaller $caller): array
    {
        $types = ChatRecords::allowed($caller);
        if (self::buyers($caller)) {
            $types[] = 'buyer';
        }

        return $types;
    }

    /** @return list<array{type: string, ref: string, token: string, title: string, sub: string}> */
    public static function search(ApiCaller $caller, string $type, string $q): array
    {
        if ($type === 'buyer') {
            return self::searchBuyers($caller, $q, 20);
        }
        $found = ChatRecords::search($caller, $type, $q);
        if ($type === 'all') {
            $found = array_slice([...$found, ...self::searchBuyers($caller, $q, 5)], 0, 25);
        }

        return $found;
    }

    public static function exists(ApiCaller $caller, string $type, string $ref): bool
    {
        if ($type === 'buyer') {
            return self::buyers($caller) && Buyer::query()->where('code', $ref)->exists();
        }

        return in_array($type, ChatRecords::allowed($caller), true) && ChatRecords::exists((string) $caller->companyId, $type, $ref);
    }

    /**
     * A mail's links, each with its card — or none where this person may not
     * read the record (the chip then says only that something is joined).
     *
     * @return list<array<string, mixed>>
     */
    public static function linksOf(ApiCaller $caller, MailMessage $m): array
    {
        $links = MailLink::query()->where('mail_account_id', $m->mail_account_id)->where('message_key', MailLink::keyOf($m))->orderBy('created_at')->orderBy('id')->get();
        if ($links->isEmpty()) {
            return [];
        }
        $chat = ChatRecords::cards($caller, $links->whereNotIn('type', ['buyer', 'ai'])->map(fn (MailLink $l) => "{$l->type}:{$l->ref}")->values()->all());

        return $links->map(function (MailLink $l) use ($caller, $chat): array {
            $card = match ($l->type) {
                'buyer' => self::buyerCard($caller, $l->ref),
                'ai' => self::intakeCard($caller, $l->ref),
                default => $chat["{$l->type}:{$l->ref}"] ?? null,
            };

            return ['id' => $l->id, 'type' => $l->type, 'ref' => $l->ref, 'card' => $card];
        })->values()->all();
    }

    /** The buyer a mail points at for AI Import: a buyer it is joined to, else the buyer of a joined order. */
    public static function buyerFor(MailMessage $m): ?string
    {
        $links = MailLink::query()->where('mail_account_id', $m->mail_account_id)->where('message_key', MailLink::keyOf($m))->get(['type', 'ref']);
        $code = $links->firstWhere('type', 'buyer')?->ref;
        if ($code !== null) {
            return Buyer::query()->where('code', $code)->value('id');
        }
        $job = $links->firstWhere('type', 'os')?->ref;

        return $job === null ? null : DB::table('os_orders')->where('company_id', $m->company_id)->whereNull('deleted_at')
            ->whereRaw("values->>'job_no' = ? or values->'job_no' @> to_jsonb(?::text)", [$job, $job])->value('buyer_id');
    }

    private static function buyers(ApiCaller $caller): bool
    {
        foreach (self::BUYER_PERMISSIONS as $p) {
            if ($caller->can($p)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{type: string, ref: string, token: string, title: string, sub: string}> */
    private static function searchBuyers(ApiCaller $caller, string $q, int $limit): array
    {
        if (! self::buyers($caller)) {
            return [];
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($q)).'%';

        return Buyer::query()->where('active', true)
            ->when(trim($q) !== '', fn (Builder $w) => $w->where(fn (Builder $x) => $x->where('name', 'ilike', $like)->orWhere('short_name', 'ilike', $like)->orWhere('code', 'ilike', $like)))
            ->orderBy('display_order')->orderBy('name')->limit($limit)->get(['code', 'name', 'short_name'])
            ->map(fn (Buyer $b) => ['type' => 'buyer', 'ref' => (string) $b->code, 'token' => (string) ($b->short_name ?: $b->name), 'title' => (string) $b->name, 'sub' => (string) $b->code])
            ->values()->all();
    }

    /** @return array<string, mixed>|null */
    private static function buyerCard(ApiCaller $caller, string $code): ?array
    {
        if (! self::buyers($caller)) {
            return null;
        }
        $b = Buyer::query()->where('code', $code)->first(['code', 'name', 'short_name']);

        return $b ? ['type' => 'buyer', 'ref' => $code, 'token' => (string) ($b->short_name ?: $b->name), 'title' => __('mail.links.kinds.buyer'),
            'status' => null, 'url' => null, 'fields' => [['label' => __('mail.links.buyer_name'), 'value' => $b->name], ['label' => __('mail.links.code'), 'value' => $b->code]]] : null;
    }

    /** @return array<string, mixed>|null */
    private static function intakeCard(ApiCaller $caller, string $id): ?array
    {
        if (! $caller->can('aiimport.intake.view') && ! $caller->can('aiimport.intake.manage')) {
            return null;
        }
        $f = IntakeFile::query()->find($id);

        return $f ? ['type' => 'ai', 'ref' => $id, 'token' => __('mail.links.kinds.ai'), 'title' => __('mail.links.kinds.ai'), 'status' => (string) $f->stage,
            'url' => '/ai-file-import/omni-file-intelligence', 'fields' => array_values(array_filter([
                ['label' => __('mail.links.family'), 'value' => $f->family],
                ['label' => __('mail.links.confidence'), 'value' => $f->confidence ? $f->confidence.'%' : null],
            ], fn ($l) => $l['value'] !== null && $l['value'] !== '')),
        ] : null;
    }
}
