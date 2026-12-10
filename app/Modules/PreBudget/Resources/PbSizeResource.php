<?php

declare(strict_types=1);

namespace App\Modules\PreBudget\Resources;

use App\Modules\Merchandise\Resources\SizeResource;

/**
 * Pre-Budget, Master Data: Size (user, 2026-12-10) — the sizes ticked on an Order Color line, added
 * and deleted from Pre-Budget itself. The same company Size master as Merchandise Desk's (one list,
 * two screens), on Pre-Budget's master permissions; a size another record points at is switched off,
 * not deleted (RefusesDeleteWhenUsed).
 */
class PbSizeResource extends SizeResource
{
    public function key(): string
    {
        return 'pb-sizes';
    }

    public function viewPermission(): string
    {
        return 'prebudget.master.view';
    }

    public function managePermission(): string
    {
        return 'prebudget.master.manage';
    }
}
