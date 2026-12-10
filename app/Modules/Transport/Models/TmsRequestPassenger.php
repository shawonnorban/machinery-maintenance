<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Models\BaseModel;

/** Someone travelling on a request — an employee from HR, or a name and phone. Transport (AnnotechERP 39). */
class TmsRequestPassenger extends BaseModel
{
    protected $table = 'tms_request_passengers';

    protected $fillable = ['request_id', 'employee_id', 'name', 'phone'];
}
