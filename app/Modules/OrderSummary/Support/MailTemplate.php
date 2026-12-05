<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Support;

use App\Modules\Identity\Models\User;
use App\Modules\OrderSummary\Models\OsMailSetting;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The look of Order Summary's edit mail (user, 2026-12-05), designed by the
 * admin in Mail Schedule. One mail only, at the set times, holding the whole
 * day's edits (the instant mail was dropped the same day: too many mails).
 *
 * The orders are grouped by a column (Department by default), each order
 * under its heading — linked to the sheet filtered to that order, as is each
 * group and the whole mail — and each change written as the sentence the
 * admin set for its column (`{before}`, `{after}`, `{column}`), else
 * "Column: before → now". A column changed several times in the day shows its
 * first value and its last. Text may hold placeholders: {name} the one it
 * goes to, {count} changes, {orders} orders, {date} today, {company}.
 */
final class MailTemplate
{
    public const KINDS = ['digest'];

    /** What the line under each order may show. */
    public const SHOW = ['by', 'at'];

    public const PLACEHOLDERS = ['digest' => ['name', 'count', 'orders', 'date', 'company']];

    /** What a column's sentence may hold. */
    public const PHRASE_PLACEHOLDERS = ['before', 'after', 'column'];

    /** Columns that never change by themselves: not offered to be mailed. */
    public const NOT_MAILED = ['serial_no', 'last_update'];

    /** Past this many orders a link is left out (the address would be too long). */
    public const MAX_LINKED = 300;

    private const HEADING = ['serial_no', 'buyer', 'style_number_name', 'job_no', 'po_number'];

    /** The built-in template (the company's language). @return array<string, mixed> */
    public static function defaults(string $kind = 'digest'): array
    {
        return [
            // In the mail's language (the app's), whatever language the admin's screen is in.
            'subject' => __('ordersummary.mailtpl.default.digest_subject', [], config('app.locale')),
            'intro' => __('ordersummary.mailtpl.default.digest_intro', [], config('app.locale')),
            'heading' => self::HEADING,
            'group_by' => 'department',
            'phrases' => [],
            'show' => self::SHOW,
            'color' => '#4f46e5',
            'signature' => '',
            'columns' => [],
        ];
    }

    /** The template: what the admin saved over the built-in one. @return array<string, mixed> */
    public static function of(?OsMailSetting $s, string $kind = 'digest'): array
    {
        return self::clean((array) (($s?->templates ?? [])['digest'] ?? []));
    }

    /** @return array<string, array<string, mixed>> */
    public static function all(?OsMailSetting $s): array
    {
        return ['digest' => self::of($s)];
    }

    /**
     * What may be kept of a template sent from the screen: known keys, known
     * columns, a #rrggbb colour, text cut to size. Missing = built-in.
     *
     * @param  list<string>|null  $keys  the sheet's column keys (null = not checked)
     * @return array<string, mixed>
     */
    public static function clean(array $raw, string $kind = 'digest', ?array $keys = null): array
    {
        $d = self::defaults();
        $known = fn ($x) => is_string($x) && ($keys === null || in_array($x, $keys, true));
        $text = fn ($v, int $max) => is_string($v) ? mb_substr(str_replace("\r\n", "\n", $v), 0, $max) : null;
        $list = fn ($v) => is_array($v) ? array_values(array_unique(array_filter($v, $known))) : null;
        $subject = $text($raw['subject'] ?? null, 200);
        $intro = $text($raw['intro'] ?? null, 2000);
        $color = is_string($raw['color'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $raw['color']) ? strtolower($raw['color']) : null;
        $group = $raw['group_by'] ?? null;
        $phrases = [];
        foreach (is_array($raw['phrases'] ?? null) ? $raw['phrases'] : [] as $k => $v) {
            $v = trim((string) $text($v, 300));
            if ($known($k) && ! in_array($k, self::NOT_MAILED, true) && $v !== '' && count($phrases) < 300) {
                $phrases[$k] = $v;
            }
        }

        return [
            'subject' => $subject !== null && trim($subject) !== '' ? $subject : $d['subject'],
            'intro' => $intro ?? $d['intro'],
            'heading' => array_slice($list($raw['heading'] ?? null) ?? $d['heading'], 0, 12),
            // '' = not grouped.
            'group_by' => $group === '' ? '' : ($known($group) && ! in_array($group, self::NOT_MAILED, true) ? $group : $d['group_by']),
            'phrases' => $phrases,
            'show' => is_array($raw['show'] ?? null) ? array_values(array_intersect(self::SHOW, $raw['show'])) : $d['show'],
            'color' => $color ?? $d['color'],
            'signature' => $text($raw['signature'] ?? null, 1000) ?? $d['signature'],
            'columns' => array_values(array_diff($list($raw['columns'] ?? null) ?? [], self::NOT_MAILED)),
        ];
    }

    /** The colour mixed nine parts with white: a head's background (mail clients skip #rrggbbaa). */
    public static function tint(string $hex, float $white = 0.9): string
    {
        $mix = fn (int $i) => (int) round(hexdec(substr($hex, $i, 2)) * (1 - $white) + 255 * $white);

        return sprintf('#%02x%02x%02x', $mix(1), $mix(3), $mix(5));
    }

    /** Placeholders filled in. @param array<string, string|int> $vars */
    public static function fill(string $text, array $vars): string
    {
        return strtr($text, collect($vars)->mapWithKeys(fn ($v, $k) => ['{'.$k.'}' => (string) $v])->all());
    }

    /** The sheet opened on just these orders (by SL), or null when there are none or too many. @param iterable<int|string|null> $serials */
    public static function link(iterable $serials): ?string
    {
        $list = collect($serials)->map(fn ($n) => (int) $n)->filter(fn ($n) => $n > 0)->unique()->sort()->values();
        if ($list->isEmpty() || $list->count() > self::MAX_LINKED) {
            return null;
        }

        return rtrim((string) config('tenancy.frontend_url'), '/').'/order-summary/list?'.$list->map(fn ($n) => 'f%5Bserial_no%5D%5B%5D='.$n)->implode('&');
    }

    /**
     * The sheet as one person sees it (Column Access), and their changes
     * without the columns hidden from them. @return array{0: Sheet, 1: Collection<int, object>}
     */
    public static function forPerson(string $companyId, string $userId, Collection $rows): array
    {
        // Built afresh each time: a queue worker lives on, and a profile may have changed since.
        $sheet = new Sheet($companyId, User::query()->find($userId));
        $hidden = $sheet->hiddenKeys();

        return [$sheet, $hidden === [] ? $rows : $rows->reject(fn ($c) => in_array($c->column_key, $hidden, true))->values()];
    }

    /** The company's name, for {company}. */
    public static function company(string $companyId): string
    {
        return (string) DB::table('companies')->where('id', $companyId)->value('name');
    }

    /**
     * Each order's changes of the day, one per column: the first value it had
     * and the last, who changed it and when last. A column back where it
     * started is left out. @return Collection<string, Collection<int, object>> by order id
     */
    public static function net(Collection $rows): Collection
    {
        return $rows->sortBy('changed_at')->groupBy('order_id')->map(fn (Collection $cells) => $cells->groupBy('column_key')
            ->map(fn (Collection $g) => (object) [
                'column_key' => $g->first()->column_key,
                'old_value' => $g->first()->old_value,
                'new_value' => $g->last()->new_value,
                'by' => $g->pluck('changed_by')->unique()->values()->all(),
                'at' => $g->last()->changed_at,
            ])
            ->reject(fn ($c) => (string) ($c->old_value ?? '') === (string) ($c->new_value ?? ''))
            ->values())
            ->filter(fn (Collection $cells) => $cells->isNotEmpty());
    }

    /**
     * One mail: its subject and body for one person.
     *
     * @param  Collection<int, object>  $rows  the person's changes (os_changes rows)
     * @param  array<string, string|int>  $vars  placeholders other than {count} and {orders}
     * @return array{0: string, 1: string}
     */
    public static function render(array $t, Collection $rows, Collection $orders, Sheet $sheet, Collection $users, array $vars): array
    {
        // In the mail's language (the app's), whatever language the admin previewing it reads.
        $was = app()->getLocale();
        app()->setLocale((string) config('app.locale'));
        try {
            return self::draw($t, $rows, $orders, $sheet, $users, $vars);
        } finally {
            app()->setLocale($was);
        }
    }

    /** @return array{0: string, 1: string} */
    private static function draw(array $t, Collection $rows, Collection $orders, Sheet $sheet, Collection $users, array $vars): array
    {
        $net = self::net($rows);
        $vars += ['count' => $net->sum(fn ($c) => $c->count()), 'orders' => $net->count(), 'date' => now(Sheet::TIMEZONE)->format('d-M-Y')];
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $para = fn (string $v) => nl2br($e(self::fill($v, $vars)));
        $labels = $sheet->columns->pluck('label', 'key');
        $color = $t['color'];
        $group = $t['group_by'] !== '' && $sheet->column($t['group_by']) && ! in_array($t['group_by'], $sheet->hiddenKeys(), true) ? $t['group_by'] : null;

        // Each order as the person sees it: its heading, group and SL.
        $items = $net->map(function (Collection $cells, string $orderId) use ($orders, $sheet, $t, $group) {
            $o = $orders[$orderId] ?? null;
            $v = $o ? $sheet->shown($sheet->read($o)) : [];
            $bits = [];
            foreach ($t['heading'] as $k) {
                $val = $k === 'serial_no' ? ($o?->serial_no !== null ? '#'.$o->serial_no : null) : self::text($v[$k] ?? null);
                if ($val !== null && trim((string) $val) !== '') {
                    $bits[] = (string) $val;
                }
            }

            return (object) [
                'heading' => implode(' · ', $bits) ?: '#?', 'cells' => $cells, 'serial' => $o && ! $o->trashed() ? $o->serial_no : null,
                'group' => $group ? trim((string) self::text($v[$group] ?? null)) : '',
            ];
        })->sortBy(fn ($i) => $i->serial ?? PHP_INT_MAX)->values();

        $out = '<div style="font:13px Segoe UI,Arial,sans-serif;color:#111827;line-height:1.45">';
        if (trim((string) $t['intro']) !== '') {
            $out .= '<p style="margin:0 0 14px">'.$para($t['intro']).'</p>';
        }
        // The day at a glance, and the way into the sheet with these orders alone.
        $all = self::link($items->pluck('serial'));
        $out .= '<table cellpadding="0" cellspacing="0" width="100%" style="border-collapse:separate;background:'.self::tint($color, 0.92).';border-radius:8px;margin:0 0 6px"><tr>'
            .'<td style="padding:10px 14px;font-size:13px">'
            .'<b style="color:'.$color.'">'.$e(__('ordersummary.mailtpl.summary', ['changes' => $vars['count'], 'orders' => $vars['orders']])).'</b>'
            .'<span style="color:#6b7280"> · '.$e($vars['date']).'</span></td>'
            .($all ? '<td align="right" style="padding:8px 14px;white-space:nowrap">'.self::button($all, __('ordersummary.mailtpl.open_all', ['count' => $vars['orders']]), $color).'</td>' : '')
            .'</tr></table>';

        $groups = $group
            ? $items->groupBy(fn ($i) => $i->group)->sortKeysUsing(fn ($a, $b) => ($a === '') <=> ($b === '') ?: strnatcasecmp((string) $a, (string) $b))
            : collect(['' => $items]);
        foreach ($groups as $name => $list) {
            $out .= '<table cellpadding="0" cellspacing="0" width="100%" style="border-collapse:separate;border:1px solid #e5e7eb;border-radius:8px;margin:16px 0 0;overflow:hidden">';
            if ($group) {
                $link = self::link($list->pluck('serial'));
                $out .= '<tr><td style="background:'.self::tint($color).';border-left:4px solid '.$color.';padding:9px 14px">'
                    .'<span style="font-size:11px;color:#6b7280;text-transform:uppercase;letter-spacing:.04em">'.$e($labels[$group] ?? $group).'</span><br>'
                    .'<b style="font-size:15px;color:'.$color.'">'.$e($name !== '' ? $name : __('ordersummary.mailtpl.no_group')).'</b>'
                    .'<span style="color:#6b7280"> · '.$e(trans_choice('ordersummary.mailtpl.orders_n', $list->count(), ['count' => $list->count()])).'</span>'
                    .($link ? ' &nbsp;<a href="'.$e($link).'" style="color:'.$color.';font-size:12px">'.$e(__('ordersummary.mailtpl.open_group')).' &rarr;</a>' : '')
                    .'</td></tr>';
            }
            foreach ($list as $i => $item) {
                $link = self::link([$item->serial]);
                $title = $link ? '<a href="'.$e($link).'" style="color:#111827;text-decoration:none">'.$e($item->heading).'</a>' : $e($item->heading);
                $out .= '<tr><td style="padding:10px 14px'.($group || $i > 0 ? ';border-top:1px solid #eef0f3' : '').'">'
                    .'<div style="font-weight:700;font-size:13.5px">'.$title.($link ? ' <a href="'.$e($link).'" style="color:'.$color.';font-weight:400;font-size:12px;text-decoration:none">&#8599;</a>' : '').'</div>'
                    .'<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin:4px 0 0">';
                foreach ($item->cells as $c) {
                    $out .= '<tr><td valign="top" style="color:'.$color.';padding:1px 8px 1px 0">&bull;</td><td style="padding:1px 0">'.self::sentence($t, $c, $labels[$c->column_key] ?? $c->column_key).'</td></tr>';
                }
                $out .= '</table>';
                $meta = [];
                if (in_array('by', $t['show'], true)) {
                    $names = collect($item->cells)->flatMap(fn ($c) => $c->by)->unique()->map(fn ($id) => $id ? ($users[$id] ?? null) : __('ordersummary.mailtpl.system'))->filter()->unique();
                    if ($names->isNotEmpty()) {
                        $meta[] = __('ordersummary.mail.by').': '.$names->implode(', ');
                    }
                }
                if (in_array('at', $t['show'], true) && ($at = collect($item->cells)->max('at'))) {
                    $meta[] = Carbon::parse($at)->setTimezone(Sheet::TIMEZONE)->format('d-M-Y h:i A');
                }
                if ($meta !== []) {
                    $out .= '<div style="margin-top:4px;font-size:11px;color:#6b7280">'.$e(implode(' · ', $meta)).'</div>';
                }
                $out .= '</td></tr>';
            }
            $out .= '</table>';
        }
        if (trim((string) $t['signature']) !== '') {
            $out .= '<p style="margin:18px 0 0;color:#4b5563">'.$para($t['signature']).'</p>';
        }

        return [self::fill($t['subject'], $vars), $out.'</div>'];
    }

    /** One change as the admin's sentence for its column, else "Column: before → now". */
    private static function sentence(array $t, object $c, string $label): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $before = self::value($c->old_value);
        $after = self::value($c->new_value);
        $phrase = $t['phrases'][$c->column_key] ?? null;
        if ($phrase !== null) {
            return strtr($e($phrase), ['{before}' => $e($before ?? '—'), '{after}' => '<b>'.$e($after ?? '—').'</b>', '{column}' => $e($label)]);
        }
        $from = $before !== null ? '<span style="color:#b91c1c;text-decoration:line-through">'.nl2br($e($before)).'</span> &rarr; ' : '';

        return '<span style="color:#4b5563">'.$e($label).':</span> '.$from.'<b style="color:#047857">'.($after !== null ? nl2br($e($after)) : '—').'</b>';
    }

    /** A logged value for reading: blank → null, a date as 05-Dec-2026. */
    private static function value(mixed $v): ?string
    {
        $v = trim((string) ($v ?? ''));
        if ($v === '') {
            return null;
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? Carbon::parse($v)->format('d-M-Y') : $v;
    }

    /** A cell's value as one line of text (lists joined). */
    private static function text(mixed $val): ?string
    {
        return is_array($val) ? implode(', ', array_map(fn ($x) => is_array($x) ? implode(' ', $x) : (string) $x, $val)) : ($val === null ? null : (string) $val);
    }

    /** A button-like link that holds up in mail clients (a table cell, not CSS on <a> alone). */
    private static function button(string $href, string $label, string $color): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);

        return '<a href="'.$e($href).'" style="display:inline-block;background:'.$color.';color:#ffffff;text-decoration:none;font-weight:600;font-size:12px;padding:7px 14px;border-radius:6px">'.$e($label).' &rarr;</a>';
    }
}
