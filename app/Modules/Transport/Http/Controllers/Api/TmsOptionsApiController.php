<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * The pick lists Transport's forms need, read with Transport's own
 * permissions — a transport admin need not hold HR's to pick a driver.
 */
class TmsOptionsApiController extends ApiController
{
    public function __invoke(): JsonResponse
    {
        // Everyone may ask for a vehicle (user, 2026-12-02), so the request form's lists are open to every signed-in user.
        abort_if($this->caller()->isMachine(), 403);
        $company = app(TenantContext::class)->companyId();
        \App\Modules\Transport\Support\TransportPlaces::ensureFactories($company);

        return ApiResponse::ok([
            'factories' => DB::table('factories')->where('company_id', $company)->orderBy('code')->get(['id', 'code', 'name'])->all(),
            // Active employees, "code — name (designation)", for a company driver or a vehicle's allocation.
            'employees' => DB::table('hr_employees as e')->leftJoin('designations as d', 'd.id', '=', 'e.designation_id')
                ->where('e.company_id', $company)->where(fn ($q) => $q->where('e.active', true)->orWhereNull('e.active'))
                ->whereNull('e.separation_date')->orderBy('e.employee_code')
                ->get(['e.id', 'e.employee_code as code', 'e.name', 'd.name as designation'])->all(),
            'vendors' => DB::table('tms_vendors')->where('company_id', $company)->orderBy('name')->get(['id', 'code', 'name', 'active'])->all(),
            'vehicles' => DB::table('tms_vehicles')->where('company_id', $company)->where('status', '!=', 'DISPOSED')->orderBy('reg_no')->get(['id', 'reg_no', 'name', 'ownership', 'vendor_id', 'driver_id', 'status', 'seats', 'licence_class', 'fuel_type', 'odometer_km'])->all(),
            // The factories first, then the other places (user: the list holds the factories; anything else is written).
            'destinations' => DB::table('tms_destinations')->where('company_id', $company)->where('active', true)
                ->orderByRaw("case when code like 'FAC-%' then 0 else 1 end")->orderBy('name')->get(['id', 'code', 'name', 'distance_km'])->all(),
            // The last price paid for each fuel, suggested on a new fill.
            'fuel_prices' => DB::table('tms_fuel_entries')->where('company_id', $company)->whereNotNull('fuel_type')
                ->orderByDesc('filled_at')->get(['fuel_type', 'unit_price'])->unique('fuel_type')->mapWithKeys(fn ($r) => [$r->fuel_type => $r->unit_price])->all(),
            'workshops' => DB::table('tms_workshops')->where('company_id', $company)->where('active', true)->orderBy('name')->get(['id', 'code', 'name'])->all(),
            'drivers' => DB::table('tms_drivers')->where('company_id', $company)->where('active', true)->orderBy('name')->get(['id', 'driver_code', 'name', 'driver_type', 'licence_class', 'phone'])->all(),
        ]);
    }
}
