<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Models\BaseModel;

/** One line of a workshop bill: the item or work, quantity, unit and amount. Transport (AnnotechERP 39). */
class TmsMaintenanceBillLine extends BaseModel
{
    protected $table = 'tms_maintenance_bill_lines';

    protected $fillable = ['bill_id', 'line_no', 'item_name', 'quantity', 'unit', 'amount'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'amount' => 'decimal:2'];
    }
}
