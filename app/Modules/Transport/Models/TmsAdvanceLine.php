<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** Spending from an advance that is no fuel fill or trip expense. Transport (AnnotechERP 39). */
class TmsAdvanceLine extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_advance_lines';

    protected $fillable = ['company_id', 'advance_id', 'spent_on', 'kind', 'amount', 'note', 'receipt_photo_id'];

    protected function casts(): array
    {
        return ['spent_on' => 'date', 'amount' => 'decimal:2'];
    }
}
