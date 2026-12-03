<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Transport → Setup → Workshops (user, 2026-12-02): a maintenance bill picks
 * its workshop from the list, so one workshop is not written three ways. The
 * names already on the bills (brought over from norbangroup-erp) become the
 * first workshops — one per name, compared trimmed and ignoring case — and
 * each bill points at its workshop; spelling variants are merged on the
 * Workshops screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tms_workshops', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code', 32);
            $table->string('name');
            $table->string('contact_person')->nullable();
            $table->string('phone', 32)->nullable();
            $table->text('address')->nullable();
            $table->text('remarks')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code'], 'tms_workshops_code_unique');
        });
        Schema::table('tms_maintenance_bills', function (Blueprint $table): void {
            $table->foreignUlid('workshop_id')->nullable()->after('workshop_name')->constrained('tms_workshops')->nullOnDelete();
        });

        $now = now();
        foreach (DB::table('tms_maintenance_bills')->whereNotNull('workshop_name')->whereRaw("trim(workshop_name) <> ''")->distinct()->pluck('company_id') as $company) {
            $names = DB::table('tms_maintenance_bills')->where('company_id', $company)->whereNotNull('workshop_name')->whereRaw("trim(workshop_name) <> ''")
                ->selectRaw('trim(workshop_name) as name, count(*) as n')->groupByRaw('trim(workshop_name)')->orderByDesc('n')->get();
            $made = [];
            $serial = 0;
            foreach ($names as $row) {
                $key = mb_strtolower(preg_replace('/\s+/', ' ', $row->name));
                if (! isset($made[$key])) {
                    $id = strtolower((string) Str::ulid());
                    DB::table('tms_workshops')->insert(['id' => $id, 'company_id' => $company, 'code' => 'WS-'.str_pad((string) ++$serial, 3, '0', STR_PAD_LEFT),
                        'name' => preg_replace('/\s+/', ' ', $row->name), 'active' => true, 'created_at' => $now, 'updated_at' => $now]);
                    $made[$key] = $id;
                }
                DB::table('tms_maintenance_bills')->where('company_id', $company)->whereRaw('trim(workshop_name) = ?', [$row->name])->update(['workshop_id' => $made[$key]]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('tms_maintenance_bills', fn (Blueprint $t) => $t->dropConstrainedForeignId('workshop_id'));
        Schema::dropIfExists('tms_workshops');
    }
};
