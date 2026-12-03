<?php

declare(strict_types=1);

namespace App\Modules\Transport\Resources;

use App\Modules\Erp\Support\ResourceDefinition;
use App\Shared\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * The shared ground of Transport's fleet lists (AnnotechERP 39, step 1): seen
 * with `transport.view`, changed with `transport.manage`; the company's own
 * rows only, a few codes kept unique within the company, and nothing deleted
 * — a vehicle is disposed, a driver or vendor switched off.
 */
abstract class TransportResource extends ResourceDefinition
{
    public function viewPermission(): string
    {
        return 'transport.view';
    }

    public function managePermission(): string
    {
        return 'transport.manage';
    }

    /**
     * Correcting a saved fleet record needs `transport.edit` (2026-12-03: the
     * HR Executive enters, the HR Head also corrects); setup lists keep their own.
     */
    public function editPermission(): ?string
    {
        return $this->managePermission() === 'transport.manage' ? 'transport.edit' : null;
    }

    public function deletable(): bool
    {
        return false;
    }

    protected function company(): string
    {
        return app(TenantContext::class)->companyId();
    }

    /** A company-owned row of another table. */
    protected function own(string $table): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists($table, 'id')->where('company_id', $this->company());
    }

    /** Unique within the company, compared as stored (after `$normalise`). */
    protected function uniqueIn(string $column, ?Model $row, string $message, ?Closure $normalise = null): Closure
    {
        $model = $this->model();
        $normalise ??= fn (string $v): string => strtoupper(trim($v));

        return function (string $attribute, mixed $value, Closure $fail) use ($model, $row, $column, $message, $normalise): void {
            $taken = $model::query()->where($column, $normalise((string) $value))
                ->when($row, fn ($q) => $q->whereKeyNot($row->getKey()))->exists();
            if ($taken) {
                $fail(__($message));
            }
        };
    }

    /**
     * The next number of a running series within the company: RC-0001, RD-0001 …
     */
    protected function nextNumber(string $column, string $prefix, int $width = 4): string
    {
        $model = $this->model();
        $last = $model::query()->where($column, 'like', $prefix.'%')->pluck($column)
            ->map(fn (string $v): int => (int) substr($v, strlen($prefix)))->max() ?? 0;

        return $prefix.str_pad((string) ($last + 1), $width, '0', STR_PAD_LEFT);
    }

    /** Dates as Y-m-d, decimals as plain strings: the screen's shape. */
    protected function date(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : ($value ?: null);
    }
}
