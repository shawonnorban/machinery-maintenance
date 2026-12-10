<?php

declare(strict_types=1);

use App\Modules\Approval\Contracts\Approvable;
use App\Modules\Approval\Support\ApprovalEntities;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An approval opens by its document's number (user, 2026-12-08: no id in a
 * URL): /approvals/PB-CNA-1226-0008. The number is kept with the request
 * when it is raised; the requests already there get theirs now (a work order
 * its work order number, any other document its approvalSummary()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approval_requests', function (Blueprint $table): void {
            $table->string('ref_no', 80)->nullable()->after('entity_id');
            $table->index(['company_id', 'ref_no']);
        });
        foreach (DB::table('approval_requests')->whereNull('ref_no')->get(['id', 'company_id', 'entity_type', 'entity_id']) as $r) {
            app(TenantContext::class)->set($r->company_id);
            $number = null;
            if ($r->entity_type === 'WORK_ORDER') {
                $number = DB::table('work_orders')->where('id', $r->entity_id)->value('work_order_number');
            } else {
                try {
                    $entity = ApprovalEntities::find($r->entity_type, $r->entity_id);
                    $number = $entity instanceof Approvable ? ($entity->approvalSummary()['number'] ?? null) : null;
                } catch (\Throwable) {
                    $number = null;
                }
            }
            if ($number) {
                DB::table('approval_requests')->where('id', $r->id)->update(['ref_no' => mb_substr((string) $number, 0, 80)]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('approval_requests', function (Blueprint $table): void {
            $table->dropIndex(['company_id', 'ref_no']);
            $table->dropColumn('ref_no');
        });
    }
};
