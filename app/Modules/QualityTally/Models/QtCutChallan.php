<?php

declare(strict_types=1);

namespace App\Modules\QualityTally\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/**
 * Cutting's challan to sewing (user, 2026-11-28): one per job, made once the
 * job's bundles cover the order and every part has passed. Quality Tally (AnnotechERP 36).
 */
class QtCutChallan extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'qt_cut_challans';

    protected $fillable = ['company_id', 'challan_no', 'job_id', 'line_id', 'challan_date', 'qty', 'bundles', 'remarks', 'created_by'];

    protected function casts(): array
    {
        return ['challan_date' => 'date', 'qty' => 'integer', 'bundles' => 'integer'];
    }
}
