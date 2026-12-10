<?php

declare(strict_types=1);

namespace App\Modules\PreBudget\Resources;

use App\Modules\Merchandise\Resources\ColourResource;

/**
 * Pre-Budget, Master Data: Colour (user, 2026-12-10) — the colours an Order Color line picks, added
 * and deleted from Pre-Budget itself. The same company Colour master as Merchandise Desk's (one list,
 * two screens), on Pre-Budget's master permissions; a colour another record points at is switched
 * off, not deleted (RefusesDeleteWhenUsed).
 */
class PbColourResource extends ColourResource
{
    public function key(): string
    {
        return 'pb-colours';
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
