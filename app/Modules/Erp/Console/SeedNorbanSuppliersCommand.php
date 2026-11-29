<?php

declare(strict_types=1);

namespace App\Modules\Erp\Console;

use App\Modules\MaterialProcurement\Database\Seeders\NorbanSupplierSeed;
use Database\Seeders\ErpMasterDataSeeder;
use Illuminate\Console\Command;

/**
 * Norban's 815 suppliers (from norbanlv's 1,350 rows, one per name) into the
 * companies named — the Supplier screen's own rules, a name already there
 * left alone, so it is safe to run again (user, 2026-11-29).
 */
class SeedNorbanSuppliersCommand extends Command
{
    protected $signature = 'erp:seed-norban-suppliers {companies* : Company codes, e.g. NGL}';

    protected $description = "Seed Norban's suppliers (norbanlv's list) into the named companies";

    public function handle(): int
    {
        $seeder = new ErpMasterDataSeeder;
        $seeder->companies = $this->argument('companies');
        $seeder->seeds = [NorbanSupplierSeed::class];
        $seeder->run();

        if ($seeder->report === []) {
            $this->error('No company with these codes.');

            return self::FAILURE;
        }
        foreach ($seeder->report as $code => $created) {
            $this->info("{$code}: ".($created['material-suppliers'] ?? 0).' suppliers created');
            foreach (array_count_values($seeder->skipped[$code] ?? []) as $reason => $times) {
                $this->warn('  skipped '.($times > 1 ? "(×{$times}) " : '').$reason);
            }
        }

        return self::SUCCESS;
    }
}
