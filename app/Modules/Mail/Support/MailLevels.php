<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use App\Modules\Mail\Models\MailLevel;
use App\Modules\Mail\Models\MailLink;
use App\Modules\Mail\Models\MailMessage;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Which Inbox mails a level shows (Mail, AnnotechERP 40; the user,
 * 2026-12-21): a level is a filter, its mails stay in the Inbox too. A mail
 * is in a level when it matches any of the level's rules —
 *   from:    the sender's address contains it ("@ca-buyer.com", "rafiq@")
 *   subject: the subject contains it ("PO", "SS27")
 *   to:      an address or name it was sent or copied to contains it
 * — or when it was added to the level by hand. Case is ignored.
 */
final class MailLevels
{
    public const FIELDS = ['from', 'subject', 'to'];

    /** Narrows a mail_messages query to the level's mails. */
    public static function filter(Builder $q, MailLevel $level): void
    {
        $q->where(function ($w) use ($level): void {
            $w->whereExists(fn ($p) => $p->selectRaw('1')->from('mail_level_messages as p')->where('p.mail_level_id', $level->id)
                ->whereColumn('p.mail_account_id', 'mail_messages.mail_account_id')
                ->whereRaw('p.message_key = coalesce(mail_messages.message_id, \'uid:\' || mail_messages.mail_folder_id || \':\' || mail_messages.uid)'));
            foreach (self::rules($level) as $rule) {
                $like = '%'.addcslashes($rule['value'], '%_\\').'%';
                match ($rule['field']) {
                    'from' => $w->orWhere('mail_messages.from_email', 'ilike', $like),
                    'subject' => $w->orWhere('mail_messages.subject', 'ilike', $like),
                    'to' => $w->orWhere(fn ($x) => $x->whereRaw('mail_messages."to"::text ilike ?', [$like])->orWhereRaw('mail_messages.cc::text ilike ?', [$like])),
                    default => null,
                };
            }
        });
    }

    /**
     * The levels a mail is in, of those given.
     *
     * @param  iterable<MailLevel>  $levels
     * @param  array<string, list<string>>  $byHand  message key => level ids it was added to by hand
     * @return list<string>
     */
    public static function of(MailMessage $m, iterable $levels, array $byHand): array
    {
        $out = [];
        $hand = $byHand[MailLink::keyOf($m)] ?? [];
        foreach ($levels as $level) {
            if (in_array($level->id, $hand, true) || self::matches($m, $level)) {
                $out[] = $level->id;
            }
        }

        return $out;
    }

    private static function matches(MailMessage $m, MailLevel $level): bool
    {
        $to = json_encode([$m->to ?? [], $m->cc ?? []], JSON_UNESCAPED_UNICODE) ?: '';
        foreach (self::rules($level) as $rule) {
            $hay = match ($rule['field']) {
                'from' => (string) $m->from_email,
                'subject' => (string) $m->subject,
                'to' => $to,
                default => '',
            };
            if ($hay !== '' && mb_stripos($hay, $rule['value']) !== false) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{field: string, value: string}> */
    public static function rules(MailLevel $level): array
    {
        return array_values(array_filter((array) ($level->rules ?? []), fn ($r): bool => is_array($r)
            && in_array($r['field'] ?? null, self::FIELDS, true) && trim((string) ($r['value'] ?? '')) !== ''));
    }
}
