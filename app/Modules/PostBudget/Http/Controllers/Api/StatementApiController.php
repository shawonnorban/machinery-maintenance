<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Http\Controllers\Api;

use App\Modules\PostBudget\Http\Controllers\Api\Concerns\FindsBudgets;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbColumn;
use App\Modules\PostBudget\Support\StatementExcel;
use App\Modules\PostBudget\Support\StatementSheet;
use App\Shared\Formula\FormulaSet;
use App\Shared\Formula\JsonbTotals;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Sheet\ListCells;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Post-Budget → Statement (AnnotechERP 41, step 4): the Statement of Budget
 * Sheet as Order Summary's sheet — one row per budget, the columns as Column
 * Setup makes them, a filter on each header, the totals row over every
 * filtered budget, Bulk Edit of the typed columns (the worked-out and
 * formula ones are read only), Excel out in the Statement's layout, and the
 * print. A merchandiser sees their team's buyers; an issuer and view_all
 * every budget.
 */
class StatementApiController extends ApiController
{
    use FindsBudgets;

    public const PER_PAGE = [25, 50, 100, 200, 500];

    private function sheet(): StatementSheet
    {
        return new StatementSheet($this->caller()->companyId, $this->caller()->user);
    }

    private function reach(): Builder
    {
        return $this->caller()->can('postbudget.issue') ? PsbBudget::query() : $this->scoped();
    }

    private function allowRead(): void
    {
        $this->allowEither('postbudget.view', 'postbudget.issue');
    }

    public function meta(): JsonResponse
    {
        $this->allowRead();
        $sheet = $this->sheet();
        $visible = $sheet->visible();
        $sources = [];
        foreach ($visible as $c) {
            if ($c->source && ! isset($sources[$c->source])) {
                $sources[$c->source] = $sheet->options($c->source);
            }
        }

        return ApiResponse::ok([
            'today' => StatementSheet::today(),
            'groups' => $sheet->groups->filter(fn ($g) => $g->active && $visible->contains('group_id', $g->id))
                ->map(fn ($g) => ['id' => $g->id, 'code' => $g->code, 'name' => $g->name, 'tone' => $g->tone])->values()->all(),
            'columns' => $visible->map(fn (PsbColumn $c) => self::columnBody($c, $sheet) + ['access' => $sheet->access($c)])->values()->all(),
            'sources' => $sources,
            'per_page' => self::PER_PAGE,
            'can' => [
                // Rows come from the budgets: none is added or deleted here.
                'create' => false, 'delete' => false, 'update' => $this->caller()->can('postbudget.update'),
                'columns' => $this->caller()->can('postbudget.columns.manage'), 'export' => $this->caller()->can('postbudget.export'), 'import' => false,
            ],
        ]);
    }

    /** A column as the sheet uses it; formulas in their stored form (the browser works them out live). */
    public static function columnBody(PsbColumn $c, StatementSheet $sheet): array
    {
        return [
            'key' => $c->key, 'label' => $c->label, 'group_id' => $c->group_id, 'type' => $c->type, 'source' => $c->source, 'multiple' => $c->multiple,
            'prefix' => $c->prefix, 'suffix' => $c->suffix, 'decimals' => $c->decimals, 'width' => $c->width, 'vertical' => $c->vertical, 'frozen' => $c->frozen,
            'required' => $c->required, 'formula' => $c->formula, 'volatile' => $sheet->formulas->isVolatile($c->key),
            'color_rules' => $c->color_rules ?? [], 'text_tone' => $c->text_tone, 'bold' => (bool) $c->bold, 'kpi' => $c->kpi, 'pair_reduce' => $c->pair_reduce,
            'is_system' => $c->is_system, 'hidden' => $c->hidden, 'computed' => StatementSheet::computed($c->key),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $this->allowRead();
        $sheet = $this->sheet();
        $request->validate(['per_page' => ['nullable', Rule::in([...array_map('strval', self::PER_PAGE), 'all'])], 'page' => ['nullable', 'integer', 'min:1'], 'q' => ['nullable', 'string', 'max:120']]);
        $query = $this->filtered($request, $sheet);
        $total = (clone $query)->count();
        $all = $request->input('per_page') === 'all';
        $perPage = $all ? max($total, 1) : (int) $request->input('per_page', 100);
        $page = (clone $query)->orderBy('budget_seq')->orderBy('revision_no')->paginate($perPage, ['*'], 'page', (int) $request->input('page', 1));
        $names = DB::table('users')->whereIn('id', collect($page->items())->flatMap(fn ($b) => [$b->created_by, $b->updated_by])->filter()->unique())->pluck('name', 'id');

        return ApiResponse::ok([
            'rows' => collect($page->items())->map(fn (PsbBudget $b) => $this->row($b, $sheet, $names))->all(),
            'page' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'per_page' => $all ? 'all' : $perPage, 'total' => $total, 'all_total' => $this->reach()->count()],
            'totals' => $this->totals(clone $query, $sheet),
        ]);
    }

    /** Distinct values of one column under the other filters — a header filter's list. */
    public function distinct(Request $request): JsonResponse
    {
        $this->allowRead();
        $sheet = $this->sheet();
        $key = (string) $request->input('column');
        $c = $sheet->column($key);
        if (! $c || $sheet->access($c) === 'none' || $sheet->formulas->isVolatile($key)) {
            return ApiResponse::ok([]);
        }
        $query = $this->filtered($request, $sheet, except: $key);
        if ($key === 'serial_no') {
            $rows = $query->selectRaw('budget_seq::text as v, count(*) as n')->groupBy('budget_seq')->orderBy('budget_seq')->limit(2000)->get();
        } elseif ($c->type === 'multi') {
            $rows = ListCells::distinct($query, $key);
        } else {
            $rows = $query->selectRaw('coalesce("values"->>?, \'\') as v, count(*) as n', [$key])->groupByRaw('1')->orderByRaw('1')->limit(2000)->get();
        }

        return ApiResponse::ok($rows->map(fn ($r) => ['value' => (string) $r->v, 'count' => (int) $r->n])->all());
    }

    /**
     * The changed budgets' typed cells (Bulk Edit). Body: rows[] of {id,
     * version, values}; a budget someone saved since it was read comes back
     * under `conflicts`.
     */
    public function update(Request $request): JsonResponse
    {
        $this->allow('postbudget.update');
        $sheet = $this->sheet();
        $request->validate(['rows' => ['required', 'array', 'min:1', 'max:500'], 'rows.*.id' => ['required', 'string', 'size:26'], 'rows.*.version' => ['required', 'integer'], 'rows.*.values' => ['present', 'array']]);
        $batch = (string) Str::ulid();
        $by = $this->caller()->auditUserId();
        [$saved, $conflicts] = DB::transaction(function () use ($request, $sheet, $batch, $by): array {
            $saved = [];
            $conflicts = [];
            foreach ($request->input('rows') as $i => $row) {
                $b = $this->scoped()->whereKey($row['id'])->lockForUpdate()->first();
                if (! $b) {
                    throw ValidationException::withMessages(["rows.{$i}.id" => __('postbudget.st.v.row_gone')]);
                }
                if ((int) $row['version'] !== $b->version) {
                    $conflicts[] = $this->row($b, $sheet);

                    continue;
                }
                [$values, $diff] = $sheet->put($b->values ?? [], (array) $row['values'], "rows.{$i}.values");
                if ($diff !== []) {
                    $b->forceFill(['values' => $values, 'version' => $b->version + 1, 'updated_by' => $by])->save();
                    $sheet->log($b, 'CELL', $diff, $batch, $by);
                }
                $saved[] = $b;
            }

            return [$saved, $conflicts];
        });

        return ApiResponse::ok(['rows' => array_map(fn (PsbBudget $b) => $this->row($b->fresh(), $sheet), $saved), 'conflicts' => $conflicts]);
    }

    /** Export Excel: the filtered (or ticked) budgets, the shown columns, as the Statement of Budget Sheet. */
    public function export(Request $request): StreamedResponse
    {
        $this->allow('postbudget.export');
        $sheet = $this->sheet();
        $request->validate(['ids' => ['nullable', 'array'], 'ids.*' => ['string', 'size:26'], 'cols' => ['nullable', 'string', 'max:4000']]);
        $query = $this->filtered($request, $sheet)->orderBy('budget_seq')->orderBy('revision_no');
        if ($request->filled('ids')) {
            $query->whereKey($request->input('ids'));
        }
        $wanted = array_filter(explode(',', (string) $request->input('cols', '')));
        $columns = $sheet->visible()->filter(fn (PsbColumn $c) => $wanted === [] || in_array($c->key, $wanted, true))->values();
        $rows = $query->get()->map(fn (PsbBudget $b) => $sheet->read($b))->all();
        $book = StatementExcel::book($columns, $sheet->groups, $rows, $this->totals($this->filtered($request, $sheet), $sheet), (string) DB::table('companies')->where('id', $this->caller()->companyId)->value('name'));
        $name = 'Statement-of-Budget-'.now(StatementSheet::TIMEZONE)->format('Y-m-d').'.xlsx';

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /* ── Helpers ────────────────────────────────────────────────────── */

    /** @return array<string, mixed> */
    private function row(PsbBudget $b, StatementSheet $sheet, $names = null): array
    {
        $names ??= DB::table('users')->whereIn('id', array_filter([$b->created_by, $b->updated_by]))->pluck('name', 'id');

        return [
            'id' => $b->id, 'serial_no' => $b->budget_seq, 'version' => $b->version, 'values' => $sheet->read($b), 'status' => $b->status,
            'created_by' => $names[$b->created_by] ?? null, 'updated_by' => $names[$b->updated_by] ?? ($names[$b->created_by] ?? null),
            'updated_at' => $b->updated_at?->toIso8601String(), 'artwork_url' => null,
        ];
    }

    /** The budgets narrowed by `q`, `f[key][]` header filters and `r[key][from|to]` ranges; `$except` leaves one column's filter out. */
    private function filtered(Request $request, StatementSheet $sheet, ?string $except = null): Builder
    {
        $query = $this->reach();
        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $query->whereRaw('LOWER("values"::text) LIKE ?', ['%'.mb_strtolower(addcslashes($search, '\\%_')).'%']);
        }
        foreach ((array) $request->input('f', []) as $key => $list) {
            $key = (string) $key;
            $c = $sheet->column($key);
            if ($key === $except || ! $c || $sheet->formulas->isVolatile($key)) {
                continue;
            }
            $list = array_map('strval', (array) $list);
            $blank = in_array('', $list, true);
            $vals = array_values(array_filter($list, fn ($v) => $v !== ''));
            $query->where(function ($q) use ($key, $c, $vals, $blank): void {
                if ($c->type === 'multi') {
                    ListCells::filter($q, $key, $vals, $blank);

                    return;
                }
                if ($key === 'serial_no') {
                    $q->whereIn('budget_seq', array_map('intval', $vals));

                    return;
                }
                $quoted = '{'.implode(',', array_map(fn ($v) => '"'.addcslashes($v, '"\\').'"', $vals)).'}';
                if ($vals !== []) {
                    $q->orWhereRaw('"values"->>? = any(?::text[])', [$key, $quoted]);
                }
                if ($blank) {
                    $q->orWhereRaw('coalesce("values"->>?, \'\') = \'\'', [$key]);
                }
            });
        }
        foreach ((array) $request->input('r', []) as $key => $range) {
            $c = $sheet->column((string) $key);
            if (! $c || $key === $except || $sheet->formulas->isVolatile((string) $key)) {
                continue;
            }
            $numeric = in_array($c->type, FormulaSet::NUMBER_TYPES, true);
            foreach (['from' => '>=', 'to' => '<='] as $side => $op) {
                $v = $range[$side] ?? null;
                if ($v === null || $v === '') {
                    continue;
                }
                $numeric
                    ? $query->whereRaw("nullif(\"values\"->>?, '')::numeric {$op} ?", [(string) $key, (float) $v])
                    : $query->whereRaw("\"values\"->>? {$op} ?", [(string) $key, (string) $v]);
            }
        }

        return $query;
    }

    /** @return array<string, float|null> SUM / AVG of each total column over every filtered budget */
    private function totals(Builder $query, StatementSheet $sheet): array
    {
        $cols = $sheet->columns->filter(fn (PsbColumn $c) => in_array($c->kpi, ['SUM', 'AVG'], true) && in_array($c->type, FormulaSet::NUMBER_TYPES, true)
            && $sheet->access($c) !== 'none' && ! $sheet->formulas->isVolatile($c->key))->values();

        return $cols->isEmpty() ? [] : JsonbTotals::of($query, $cols);
    }
}
