<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Transport\Models\TmsWorkshop;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Merging a workshop written another way ("JK Motors" into "J K Motors"):
 * its bills move to the kept workshop and take its name, and the variant is
 * deleted. Transport → Setup → Workshops.
 */
class TmsWorkshopApiController extends ApiController
{
    public function merge(Request $request, string $workshop): JsonResponse
    {
        $this->allow('transport.setup');
        $from = TmsWorkshop::query()->find($workshop);
        abort_if($from === null, 404);
        $into = $request->validate(['into' => ['required', 'string', Rule::exists('tms_workshops', 'id')->where('company_id', app(TenantContext::class)->companyId())]])['into'];
        if ($into === $from->id) {
            throw ValidationException::withMessages(['into' => __('transport.ws.v.same')]);
        }
        $keep = TmsWorkshop::query()->findOrFail($into);
        $moved = DB::transaction(function () use ($from, $keep): int {
            $n = DB::table('tms_maintenance_bills')->where('workshop_id', $from->id)->update(['workshop_id' => $keep->id, 'workshop_name' => $keep->name]);
            $from->delete();

            return $n;
        });

        return ApiResponse::ok(['moved' => $moved, 'into' => $keep->name]);
    }
}
