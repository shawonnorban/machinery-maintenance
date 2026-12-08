<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Support;

use App\Modules\Identity\Models\LookupTable;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRole;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbChange;
use App\Modules\PostBudget\Models\PsbColumn;
use App\Modules\PostBudget\Models\PsbGroup;
use App\Modules\PostBudget\Models\PsbIssueLine;
use App\Shared\Formula\Formula;
use App\Shared\Formula\FormulaSet;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One company's Statement sheet (AnnotechERP 41, step 4) as it stands:
 * groups and columns (StatementCatalog to start, Column Setup after), their
 * formulas worked out together, and what this user may see and edit. A row
 * is a budget: its worked-out figures (figures()) are put into its values
 * whenever the budget, its import or an issue changes (refresh()), beside
 * the columns typed on the sheet; the formulas are worked out over both.
 */
final class StatementSheet
{
    public const TIMEZONE = 'Asia/Dhaka';

    public const STATUS_LABELS = ['OPEN' => 'Open', 'REVISED' => 'Revised', 'CLOSED' => 'Closed', 'LEGACY' => 'Legacy'];

    /** Head → the Statement's column key. */
    public const HEAD_KEYS = [Heads::YARN => 'yarn', Heads::KNIT => 'knitting', Heads::DYE => 'dyeing', Heads::WOVEN => 'woven', Heads::AOP => 'aop', Heads::ACC => 'accessories', Heads::EMB => 'embellishment', Heads::CM => 'cm'];

    /** @var Collection<int, PsbColumn> */
    public Collection $columns;

    /** @var Collection<int, PsbGroup> */
    public Collection $groups;

    public FormulaSet $formulas;

    /** @var array<int|string, true>|null */
    private ?array $roles = null;

    /** @var array<string, list<array{value: string, label: string}>> */
    private array $options = [];

    public function __construct(public readonly string $companyId, public readonly ?User $user = null)
    {
        StatementCatalog::ensure($companyId);
        $this->groups = PsbGroup::query()->where('company_id', $companyId)->orderBy('sort_order')->get();
        $order = $this->groups->pluck('sort_order', 'id');
        $this->columns = PsbColumn::query()->where('company_id', $companyId)->get()
            ->sortBy(fn (PsbColumn $c) => [$order[$c->group_id] ?? 0, $c->sort_order])->values();
        $this->formulas = new FormulaSet($this->columns->mapWithKeys(fn (PsbColumn $c) => [$c->key => ['formula' => $c->formula, 'type' => $c->type, 'decimals' => $c->decimals, 'reduce' => $c->pair_reduce]])->all());
        if ($user) {
            $this->roles = array_fill_keys(UserRole::query()->where('company_id', $companyId)->where('user_id', $user->id)->pluck('role_id')->map(fn ($id) => (string) $id)->all(), true);
        }
    }

    public static function today(): string
    {
        return now(self::TIMEZONE)->toDateString();
    }

    public function column(string $key): ?PsbColumn
    {
        return $this->columns->firstWhere('key', $key);
    }

    public static function computed(string $key): bool
    {
        return in_array($key, StatementCatalog::COMPUTED, true);
    }

    /** none, view or edit — role grants in Column Setup; formula, system and worked-out columns read only. */
    public function access(PsbColumn $c): string
    {
        $grant = 'edit';
        if ($this->roles !== null && ! empty($c->role_access)) {
            $grant = 'none';
            foreach ($c->role_access as $role => $g) {
                if (isset($this->roles[(string) $role])) {
                    $grant = self::wider($grant, (string) $g);
                }
            }
            if (array_diff_key($this->roles, $c->role_access) !== []) {
                $grant = 'edit';
            }
        }
        if ($grant === 'edit' && ($this->formulas->isFormula($c->key) || $c->type === 'system' || self::computed($c->key))) {
            return 'view';
        }

        return $grant;
    }

    private static function wider(string $a, string $b): string
    {
        $rank = ['none' => 0, 'view' => 1, 'edit' => 2];

        return ($rank[$b] ?? 0) > ($rank[$a] ?? 0) ? $b : $a;
    }

    /** @return Collection<int, PsbColumn> */
    public function visible(): Collection
    {
        return $this->columns->filter(fn (PsbColumn $c) => ! $c->hidden && $this->access($c) !== 'none')->values();
    }

    /** @return list<array{value: string, label: string}> */
    public function options(string $source): array
    {
        if (isset($this->options[$source])) {
            return $this->options[$source];
        }
        $list = str_starts_with($source, 'lookup:') ? $this->lookup(substr($source, 7)) : collect();

        return $this->options[$source] = collect($list)->map(fn ($v) => trim((string) $v))->filter()->unique()->values()
            ->map(fn (string $v) => ['value' => $v, 'label' => $v])->all();
    }

    /** @return Collection<int, string> */
    private function lookup(string $code): Collection
    {
        $table = LookupTable::query()->visible()->where('code', $code)->orderByRaw('company_id is null')->first();

        return $table ? $table->values()->visible()->where('active', true)->orderBy('sort_order')->orderBy('name')->pluck('name') : collect();
    }

    /* ── Typed values ──────────────────────────────────────────────── */

    public function normalize(PsbColumn $c, mixed $raw, string $field): mixed
    {
        if (is_string($raw)) {
            $raw = trim($raw);
        }
        if (Formula::blank($raw)) {
            return null;
        }
        $fail = fn (string $msg) => throw ValidationException::withMessages([$field => __("postbudget.st.v.{$msg}", ['column' => $c->label])]);
        switch ($c->type) {
            case 'number':
            case 'money':
            case 'percent':
            case 'days':
                $n = Formula::num($raw);
                if ($n === null || abs($n) > 1e12) {
                    $fail('number');
                }

                return Formula::round($n, $c->type === 'days' ? 0 : (int) ($c->decimals ?? 2));
            case 'date':
                $s = is_string($raw) ? $raw : '';
                if (Formula::day($s) === null) {
                    $fail('date');
                }

                return substr($s, 0, 10);
            case 'dropdown':
                return $this->pick($c, (string) $raw, $fail);
            case 'multi':
                $list = is_array($raw) ? $raw : preg_split('/\s*[,\n]\s*/', (string) $raw);
                $out = [];
                foreach ($list as $v) {
                    $v = trim((string) $v);
                    if ($v !== '') {
                        $out[] = $c->source ? $this->pick($c, $v, $fail) : mb_substr($v, 0, 120);
                    }
                }

                return array_values(array_unique($out)) ?: null;
            case 'system':
                return null;
            case 'longtext':
                return mb_substr(is_array($raw) ? implode(', ', $raw) : (string) $raw, 0, 5000);
            default:
                return mb_substr(is_array($raw) ? implode(', ', $raw) : (string) $raw, 0, 500);
        }
    }

    private function pick(PsbColumn $c, string $v, callable $fail): string
    {
        if (! $c->source) {
            return mb_substr($v, 0, 255);
        }
        foreach ($this->options($c->source) as $o) {
            if (mb_strtolower($o['value']) === mb_strtolower($v)) {
                return $o['value'];
            }
        }

        $fail('option');
    }

    /**
     * Typed values onto a row: only columns this user may edit, each value
     * checked, then the formulas worked out.
     *
     * @return array{0: array<string, mixed>, 1: array<string, array{0: mixed, 1: mixed}>}
     */
    public function put(array $values, array $input, string $fieldPrefix): array
    {
        $next = $values;
        foreach ($input as $key => $raw) {
            $c = $this->column((string) $key);
            if ($c === null || $c->hidden || $c->type === 'system' || $this->formulas->isFormula($c->key) || self::computed($c->key)) {
                continue;
            }
            if ($this->access($c) !== 'edit') {
                if (! $this->same($values[$key] ?? null, $raw)) {
                    throw ValidationException::withMessages(["{$fieldPrefix}.{$key}" => __('postbudget.st.v.read_only', ['column' => $c->label])]);
                }

                continue;
            }
            $next[$key] = $this->normalize($c, $raw, "{$fieldPrefix}.{$key}");
        }
        $next = $this->formulas->apply($next, self::today());
        $next = array_filter($next, fn ($v) => ! Formula::blank($v));

        return [$next, $this->diff($values, $next)];
    }

    /** @return array<string, array{0: mixed, 1: mixed}> */
    public function diff(array $old, array $new): array
    {
        $out = [];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
            if (! $this->same($old[$key] ?? null, $new[$key] ?? null)) {
                $out[$key] = [$old[$key] ?? null, $new[$key] ?? null];
            }
        }

        return $out;
    }

    private function same(mixed $a, mixed $b): bool
    {
        if (Formula::blank($a) || Formula::blank($b)) {
            return Formula::blank($a) && Formula::blank($b);
        }
        $x = is_array($a) ? null : Formula::num($a);
        $y = is_array($b) ? null : Formula::num($b);
        if ($x !== null && $y !== null) {
            return abs($x - $y) < 1e-9;
        }

        return Formula::text($a) === Formula::text($b);
    }

    /** A budget as the sheet shows it: its stored values plus the day-dependent ones and its SL. */
    public function read(PsbBudget $b): array
    {
        $values = $this->formulas->apply($b->values ?? [], self::today(), true);
        $values['serial_no'] = $b->budget_seq;

        return array_filter($values, fn ($v) => ! Formula::blank($v));
    }

    /* ── Worked-out figures ────────────────────────────────────────── */

    /**
     * A budget's figures from its jobs, lines and issues, keyed as the
     * Statement's worked-out columns.
     *
     * @return array<string, mixed>
     */
    public static function figures(PsbBudget $b): array
    {
        $b->loadMissing('jobs.lines');
        $lines = $b->jobs->flatMap->lines;
        $issued = PsbIssueLine::query()->join('psb_issues as i', 'i.id', '=', 'psb_issue_lines.issue_id')->whereNull('i.cancelled_at')
            ->whereIn('psb_issue_lines.budget_line_id', $lines->pluck('id')->all() ?: ['-'])
            ->groupBy('psb_issue_lines.budget_line_id')->selectRaw('psb_issue_lines.budget_line_id as line, sum(psb_issue_lines.usd) as usd')->pluck('usd', 'line');
        $out = [
            'budget_no' => $b->label(), 'status' => self::STATUS_LABELS[$b->status] ?? $b->status, 'contract_no' => $b->contract_no, 'buyer' => $b->buyer_name,
            'budget_date' => $b->budget_date?->toDateString(), 'job_no' => $b->jobs->pluck('job_no')->values()->all() ?: null,
            'qty' => round((float) $b->jobs->sum('qty'), 3), 'value' => round((float) $b->jobs->sum('fob_value'), 2),
        ];
        foreach (self::HEAD_KEYS as $head => $key) {
            $sum = (float) $lines->where('head', $head)->sum('usd');
            $out[$key] = $lines->contains('head', $head) ? round($sum, 2) : null;
        }
        $accIds = $lines->where('head', Heads::ACC)->pluck('id');
        $out['acc_issued'] = $accIds->isEmpty() ? null : round((float) $accIds->sum(fn ($id) => (float) ($issued[$id] ?? 0)), 2);
        $out['issued'] = round((float) $issued->sum(), 2) ?: null;
        // Yarn / Woven Fabric are issued by contract (user, 2026-12-07): each counts once, when the head as a whole is over.
        $pooled = $lines->filter(fn ($l) => in_array($l->head, Heads::BY_CONTRACT, true));
        $out['over_lines'] = ($lines->diff($pooled)->filter(fn ($l) => (float) ($issued[$l->id] ?? 0) - $l->usd >= 0.005)->count()
            + $pooled->groupBy('head')->filter(fn ($g) => $g->sum(fn ($l) => (float) ($issued[$l->id] ?? 0)) - $g->sum('usd') >= 0.005)->count()) ?: null;

        return $out;
    }

    /** The budget's worked-out figures and formulas put into its values (typed cells kept); saved quietly when they changed. */
    public function refresh(PsbBudget $b): void
    {
        $values = $b->values ?? [];
        foreach (StatementCatalog::COMPUTED as $key) {
            unset($values[$key]);
        }
        $next = $this->formulas->apply([...$values, ...self::figures($b)], self::today());
        $next = array_filter($next, fn ($v) => ! Formula::blank($v));
        if ($this->diff($b->values ?? [], $next) !== []) {
            $b->forceFill(['values' => $next])->saveQuietly();
        }
    }

    /** Every budget again (after a formula changed, or by `postbudget:refresh-statement`); returns how many changed. */
    public function recalculateAll(?string $by = null): int
    {
        $changed = 0;
        PsbBudget::query()->where('company_id', $this->companyId)->orderBy('id')->chunkById(100, function ($rows) use (&$changed): void {
            foreach ($rows as $b) {
                $before = $b->values ?? [];
                $this->refresh($b);
                $changed += $this->diff($before, $b->values ?? []) !== [] ? 1 : 0;
            }
        });

        return $changed;
    }

    /** @param  array<string, array{0: mixed, 1: mixed}>  $diff */
    public function log(PsbBudget $b, string $kind, array $diff, string $batch, ?string $by): void
    {
        $base = ['company_id' => $this->companyId, 'subject' => 'BUDGET', 'subject_id' => $b->id, 'buyer_id' => $b->buyer_id, 'kind' => $kind, 'batch' => $batch, 'changed_by' => $by, 'changed_at' => now()];
        $rows = [];
        foreach ($diff as $key => [$old, $new]) {
            $rows[] = ['id' => (string) Str::ulid(), ...$base, 'column_key' => mb_substr((string) $key, 0, 64),
                'old_value' => Formula::blank($old) ? null : Formula::text($old), 'new_value' => Formula::blank($new) ? null : Formula::text($new)];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            PsbChange::query()->insert($chunk);
        }
    }

    /** Refresh one budget's Statement row (after a save, an import or an issue). */
    public static function touch(PsbBudget $b): void
    {
        (new self($b->company_id))->refresh($b->fresh(['jobs.lines']) ?? $b);
    }
}
