<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Support;

use App\Modules\Platform\Support\LicensedModules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The GL sources the system posts through (Link Ref => names), offered on
 * Ledger Integration Setup from the first visit. Each needs its COA lines
 * (a debit and a credit ledger) before it posts anything.
 */
final class LedgerSources
{
    /** Machinery & Maintenance's costs, by kind. */
    public const MACHINERY = [
        'MACHINERY_PARTS' => ['Machinery — Spare Parts Used', 'মেশিনারি — ব্যবহৃত স্পেয়ার পার্টস'],
        'MACHINERY_LABOUR' => ['Machinery — Maintenance Labour', 'মেশিনারি — রক্ষণাবেক্ষণ শ্রম'],
        'MACHINERY_VENDOR' => ['Machinery — Vendor & External Service', 'মেশিনারি — ভেন্ডর ও বাইরের সার্ভিস'],
        'MACHINERY_OTHER' => ['Machinery — Other Costs', 'মেশিনারি — অন্যান্য খরচ'],
    ];

    /**
     * Transport's costs (AnnotechERP 39, step 5), offered only to a company
     * that has Transport. The driver pay source is the rental drivers' night
     * bill and OT, paid by Transport; a company driver's goes with his salary.
     */
    public const TRANSPORT = [
        'TMS_FUEL' => ['Transport — Fuel', 'পরিবহন — জ্বালানি'],
        'TMS_MAINTENANCE' => ['Transport — Vehicle Maintenance', 'পরিবহন — গাড়ি রক্ষণাবেক্ষণ'],
        'TMS_RENT' => ['Transport — Vehicle Rent', 'পরিবহন — গাড়ি ভাড়া'],
        'TMS_DRIVER_PAY' => ['Transport — Rental Driver Night Bill & OT', 'পরিবহন — ভাড়ার চালকের নাইট বিল ও OT'],
        'TMS_TRIP_EXPENSE' => ['Transport — Trip & Road Expenses', 'পরিবহন — ট্রিপ ও পথের খরচ'],
        'TMS_FINE' => ['Transport — Traffic Fines', 'পরিবহন — ট্রাফিক জরিমানা'],
        'TMS_PAPERS' => ['Transport — Vehicle Papers & Renewal', 'পরিবহন — গাড়ির কাগজ ও নবায়ন'],
    ];

    /** A Machinery cost's kind (its source type) => the GL source it posts through. */
    public const COST_SOURCE = [
        'PARTS' => 'MACHINERY_PARTS',
        'LABOR' => 'MACHINERY_LABOUR',
        'VENDOR' => 'MACHINERY_VENDOR',
        'EXTERNAL_SERVICE' => 'MACHINERY_VENDOR',
        'TRANSPORT' => 'MACHINERY_OTHER',
        'MANUAL' => 'MACHINERY_OTHER',
    ];

    /** @return list<string> every Link Ref the system posts by — kept as it is on Ledger Integration Setup */
    public static function systemRefs(): array
    {
        return [...array_keys(self::MACHINERY), ...array_keys(self::TRANSPORT)];
    }

    public static function ensure(string $companyId): void
    {
        $sources = self::MACHINERY + (LicensedModules::isEnabled($companyId, 'TRANSPORT') ? self::TRANSPORT : []);
        foreach ($sources as $ref => [$name, $nameBn]) {
            $exists = DB::table('acc_gl_sources')->where('company_id', $companyId)->where('link_ref', $ref)->exists();
            if (! $exists && ! DB::table('acc_gl_sources')->where('company_id', $companyId)->where('name', $name)->exists()) {
                DB::table('acc_gl_sources')->insert([
                    'id' => (string) Str::ulid(), 'company_id' => $companyId, 'name' => $name, 'name_bn' => $nameBn, 'mapping_type' => 'GENERAL',
                    'link_ref' => $ref, 'final_bill_collection' => false, 'editable_from_gl' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }
}
