<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Console;

use App\Modules\PostBudget\Support\StatementSheet;
use App\Modules\Tenancy\Models\Company;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Post-Budget → Statement: every budget's row worked out again — its figures
 * from the budget's lines and issues, then the formulas (after a deploy, or
 * when a row looks stale). `--company=DAL` for one company.
 */
class RefreshStatementCommand extends Command
{
    protected $signature = 'postbudget:refresh-statement {--company= : Company code (or id); every company when left out}';

    protected $description = 'Work every post-budget Statement row out again (figures and formulas).';

    public function handle(): int
    {
        $query = Company::query();
        if ($c = $this->option('company')) {
            $query->where(fn ($q) => $q->where('code', $c)->orWhere('id', $c));
        }
        foreach ($query->get() as $company) {
            app(TenantContext::class)->set($company->id);
            $n = (new StatementSheet($company->id))->recalculateAll();
            $this->line("{$company->code}: {$n} budget(s) changed");
        }

        return self::SUCCESS;
    }
}
