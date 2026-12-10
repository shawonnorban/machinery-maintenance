<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Console;

use App\Modules\OrderSummary\Models\OsMailSetting;
use App\Modules\OrderSummary\Support\BudgetStatusWatch;
use App\Modules\OrderSummary\Support\MailDigest;
use App\Modules\Tenancy\Models\Company;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Order Summary's edit mail (AnnotechERP 32): every minute, each company
 * whose Mail Schedule has a time now due gets its waiting edits sent —
 * after Budget Status changes are looked for (BudgetStatusWatch).
 */
class SendEditDigest extends Command
{
    protected $signature = 'ordersummary:mail-digest {--company= : one company id}';

    protected $description = 'Send Order Summary edit mails whose scheduled time has come.';

    public function handle(TenantContext $context): int
    {
        $now = CarbonImmutable::now();
        $enabled = OsMailSetting::query()->withoutGlobalScopes()->where('enabled', true)->pluck('company_id')->all();
        // Budget Status changes are looked for in every company with orders (BudgetStatusWatch), mail on or not.
        $ids = DB::table('os_orders')->whereNull('deleted_at')->distinct()->pluck('company_id')->merge($enabled)->unique();
        if ($this->option('company')) {
            $ids = $ids->intersect([$this->option('company')]);
        }
        foreach (Company::query()->whereKey($ids->all())->where('status', 'ACTIVE')->get() as $company) {
            $context->forget();
            $context->set($company->id);
            try {
                $moved = BudgetStatusWatch::sweep($company->id);
                if ($moved > 0) {
                    $this->line(sprintf('%-20s budget status changed:%d', $company->code, $moved));
                }
                if (! in_array($company->id, $enabled, true)) {
                    continue;
                }
                $r = MailDigest::run($company->id, $now);
                if ($r['changes'] > 0 || $r['sent'] > 0 || isset($r['skipped'])) {
                    $this->line(sprintf('%-20s sent:%d changes:%d %s', $company->code, $r['sent'], $r['changes'], $r['skipped'] ?? ''));
                }
            } catch (Throwable $e) {
                report($e);
                $this->error("{$company->code}: {$e->getMessage()}");
            }
        }
        $context->forget();

        return self::SUCCESS;
    }
}
