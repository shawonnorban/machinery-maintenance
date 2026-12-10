<?php

declare(strict_types=1);

namespace App\Modules\Erp\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A master row is deleted only while nothing points at it (user, 2026-12-10:
 * colours and sizes added and deleted at will). A foreign key that is
 * `nullOnDelete` would let the delete through and quietly blank the other
 * record's colour (Dye House, Cutting …) — so every table whose key points at
 * this one is asked first, found in pg_constraint, and the delete is refused
 * with the kit's "in use — deactivate it instead".
 */
trait RefusesDeleteWhenUsed
{
    public function beforeDelete(Model $row): void
    {
        // Asked each time (a delete is rare): what points at this table may change with a migration.
        $refs = DB::select(
            "select c.conrelid::regclass::text as tbl, a.attname as col from pg_constraint c
             join pg_attribute a on a.attrelid = c.conrelid and a.attnum = any(c.conkey)
             where c.contype = 'f' and c.confrelid = ?::regclass",
            [$row->getTable()],
        );
        foreach ($refs as $ref) {
            if (DB::table($ref->tbl)->where($ref->col, $row->getKey())->exists()) {
                throw ValidationException::withMessages(['id' => __('erp.in_use')]);
            }
        }
    }
}
