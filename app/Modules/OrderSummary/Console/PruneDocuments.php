<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Console;

use App\Modules\OrderSummary\Support\OrderDocuments;
use App\Shared\Files\Models\FileAttachment;
use App\Shared\Scopes\TenantScope;
use Illuminate\Console\Command;
use Throwable;

/**
 * Document files no order ever took (user, 2026-12-04): uploaded on Create New
 * for a row that was then removed, or a page left without saving. A file
 * waits a day — a long entry is still being made — then goes with its bytes.
 * A file an order names (a deleted order too) is never touched.
 */
class PruneDocuments extends Command
{
    protected $signature = 'ordersummary:prune-documents {--hours=24 : how old an unclaimed file must be}';

    protected $description = 'Remove Order Summary Document files that no order took.';

    public function handle(): int
    {
        $before = now()->subHours(max(1, (int) $this->option('hours')));
        $gone = 0;
        FileAttachment::withoutGlobalScope(TenantScope::class)
            ->where('attachable_type', OrderDocuments::ATTACHABLE)->where('created_at', '<', $before)
            ->orderBy('id')->chunkById(200, function ($files) use (&$gone): void {
                foreach ($files as $file) {
                    try {
                        if (! OrderDocuments::named($file->id)) {
                            OrderDocuments::erase($file);
                            $gone++;
                        }
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
        $this->line("removed {$gone} unclaimed document file(s)");

        return self::SUCCESS;
    }
}
