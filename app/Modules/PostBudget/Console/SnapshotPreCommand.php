<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Console;

use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Support\PreBudgetSource;
use App\Modules\PreBudget\Models\PbBudget;
use App\Modules\Tenancy\Models\Company;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Post-Budget → Pre vs Post: the pre-budget's figures kept on each
 * post-budget made from one (those without them; `--all` takes them again),
 * and its jobs not yet linked to their pre rows linked by Job No or style.
 */
class SnapshotPreCommand extends Command
{
    protected $signature = 'postbudget:snapshot-pre {--all : Take them again where already kept}';

    protected $description = 'Keep each post-budget\'s pre-budget figures (Pre vs Post).';

    public function handle(): int
    {
        foreach (Company::query()->get() as $company) {
            app(TenantContext::class)->set($company->id);
            $n = 0;
            $budgets = PsbBudget::query()->whereNotNull('pre_budget_id')->when(! $this->option('all'), fn ($q) => $q->whereNull('pre_snapshot'))->get();
            foreach ($budgets as $b) {
                if ($pb = PbBudget::query()->find($b->pre_budget_id)) {
                    $b->forceFill(['pre_snapshot' => PreBudgetSource::snapshot($pb)])->saveQuietly();
                    // Jobs not yet linked to their pre rows: by Job No, else by style (step 5b).
                    foreach ($b->jobs()->get() as $j) {
                        if (empty($j->pre_keys)) {
                            $j->forceFill(['pre_keys' => PreBudgetSource::match($b->pre_snapshot, $j->job_no, $j->styles ?: array_filter([$j->style]))])->saveQuietly();
                        }
                    }
                    $n++;
                }
            }
            $this->line("{$company->code}: {$n} post-budget(s)");
        }

        return self::SUCCESS;
    }
}
