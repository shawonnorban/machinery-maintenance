<?php

declare(strict_types=1);

namespace App\Modules\Transport\Support;

use App\Modules\Transport\Models\TmsDestination;
use Illuminate\Support\Facades\DB;

/**
 * The request form's destination list holds the company's factories (user,
 * 2026-12-02); a place not on it is written by the requester. Each factory is
 * kept as a destination (FAC-NCL "NCL — Norban Comtex Ltd"), added the first
 * time the list is asked for after the factory exists.
 */
final class TransportPlaces
{
    public static function ensureFactories(string $companyId): void
    {
        $have = DB::table('tms_destinations')->where('company_id', $companyId)->where('code', 'like', 'FAC-%')->pluck('code')->all();
        foreach (DB::table('factories')->where('company_id', $companyId)->whereNotNull('code')->get(['code', 'name', 'address']) as $f) {
            $code = 'FAC-'.strtoupper((string) $f->code);
            if (! in_array($code, $have, true)) {
                TmsDestination::query()->create(['company_id' => $companyId, 'code' => $code, 'name' => $f->code.' — '.$f->name, 'address' => $f->address, 'active' => true]);
            }
        }
    }
}
