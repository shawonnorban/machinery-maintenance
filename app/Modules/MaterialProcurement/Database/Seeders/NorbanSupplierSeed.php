<?php

declare(strict_types=1);

namespace App\Modules\MaterialProcurement\Database\Seeders;

use App\Modules\Erp\Support\MasterSeed;
use App\Modules\Erp\Support\ResourceSeeder;

/**
 * Norban's own suppliers (user, 2026-11-29: "সব গুলো সাপ্লায়ার … সিডার
 * বানাবে"): the 1,350 rows of norbanlv's supplier list, one per name (815 —
 * Norban keeps the same mill once per type: Knit, Woven, Accessories, Trims;
 * here the types go together into Goods / Service), through the Supplier
 * screen's own rules. Matched on the name: one already there is left as it
 * is, so this can run again. Not in erp:seed-masters (every company gets
 * that); `php artisan erp:seed-norban-suppliers NGL` puts them in one company.
 *
 * Data: Database/Data/norban_suppliers.json — code, name, short name, type
 * (Bangladesh = LOCAL_NON_EPZ, else FOREIGN), contact person, goods/service,
 * VAT, TIN, address.
 */
final class NorbanSupplierSeed extends MasterSeed
{
    public const FILE = __DIR__.'/../Data/norban_suppliers.json';

    public function seed(ResourceSeeder $s): void
    {
        $rows = json_decode((string) file_get_contents(self::FILE), true, flags: JSON_THROW_ON_ERROR);
        $s->seed('material-suppliers', array_map(fn (array $r) => array_filter($r, fn ($v) => $v !== null), $rows), ['name']);
    }
}
