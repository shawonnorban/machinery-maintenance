<?php

declare(strict_types=1);

namespace App\Modules\Transport\Database\Seeders;

use App\Modules\Erp\Support\MasterSeed;
use App\Modules\Erp\Support\ResourceSeeder;

/**
 * Transport → sample setup (AnnotechERP 39): the company's factories and the
 * places a garment factory's vehicles usually go, and one rental vendor. Vehicles, drivers and bills
 * come from the company's own data (transport:import-norban for Norban), and
 * the driver pay amounts are the company's to enter — none are seeded.
 */
final class TransportMasterSeed extends MasterSeed
{
    public function seed(ResourceSeeder $s): void
    {
        // Every factory of the company is a place trips go to (NCL, HAL, NFL …).
        $company = app(\App\Shared\Tenancy\TenantContext::class)->companyId();
        $factories = \Illuminate\Support\Facades\DB::table('factories')->where('company_id', $company)->whereNotNull('code')->orderBy('code')->get(['code', 'name', 'address']);
        $s->seed('transport-destinations', $factories->map(fn ($f) => ['code' => 'FAC-'.strtoupper((string) $f->code), 'name' => $f->code.' — '.$f->name, 'address' => $f->address])->all());
        $s->seed('transport-destinations', array_map(fn (array $d) => ['code' => $d[0], 'name' => $d[1], 'address' => $d[2], 'distance_km' => $d[3]], [
            ['DST-001', 'Chittagong Port (CFS)', 'Chattogram Port, Chattogram', 265],
            ['DST-002', 'Hazrat Shahjalal International Airport', 'Kurmitola, Dhaka 1229', 28],
            ['DST-003', 'Head Office, Gulshan', 'Gulshan Avenue, Dhaka 1212', 32],
            ['DST-004', 'Kamalapur ICD', 'Kamalapur, Dhaka 1217', 30],
            ['DST-005', 'Ashulia (Buyer Liaison Office)', 'Ashulia, Savar, Dhaka', 18],
        ]));
        $s->seed('transport-vendors', [
            ['code' => 'VEN-001', 'name' => 'Rahman Rent-A-Car', 'contact_person' => 'Mizanur Rahman', 'phone' => '01711-445566', 'address' => 'Mirpur 10, Dhaka 1216'],
        ]);
    }
}
