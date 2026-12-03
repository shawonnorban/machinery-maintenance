<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Transport\Models\TmsBillPosting;
use App\Modules\Transport\Support\TransportTime;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Maintenance bills posted to Accounts (user, 2026-12-03: "পোস্টিং দেয়া মানেই
 * অ্যাকাউন্টে বিল দিয়ে দেওয়া — তারপর এখানে আর কোন কাজ নেই"). Transport ticks
 * bills and posts them: one posting list, POST-2612-0001, with its date and a
 * note, printed to go with the bills and signed for by Accounts. The rest is
 * Accounts' on its own page. Old bills are posted the same way, their day put
 * in by hand. A posting is undone only with a reason (a bill handed over by
 * mistake, or given back); each step is logged.
 */
class TmsBillPostingApiController extends ApiController
{
    public function post(Request $request): JsonResponse
    {
        $this->allow('transport.manage');
        $data = $request->validate([
            'bill_ids' => ['required', 'array', 'min:1', 'max:2000'], 'bill_ids.*' => ['string', 'size:26'],
            'posted_on' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $bills = $this->bills($data['bill_ids']);
        $done = $bills->where('posting_status', 'POSTED');
        if ($done->isNotEmpty()) {
            throw ValidationException::withMessages(['bill_ids' => __('transport.post.v.already_posted', ['nos' => $done->pluck('bill_no')->take(5)->implode(', ')])]);
        }
        $user = $this->caller()->auditUserId();
        $posting = DB::transaction(function () use ($data, $bills, $user): TmsBillPosting {
            $posting = TmsBillPosting::query()->create(['posting_no' => TransportTime::next(TmsBillPosting::class, 'posting_no', 'POST'), 'posted_on' => $data['posted_on'],
                'note' => $data['note'] ?? null, 'created_by' => $user]);
            DB::table('tms_maintenance_bills')->whereIn('id', $bills->pluck('id'))
                ->update(['posting_status' => 'POSTED', 'posting_id' => $posting->id, 'posted_on' => $data['posted_on'], 'posted_by' => $user, 'updated_at' => now()]);
            $this->log($bills->pluck('id')->all(), 'POSTED', $data['posted_on'], $posting->id, $data['note'] ?? null);

            return $posting;
        });

        return ApiResponse::created($this->sheet($posting->id));
    }

    /** A posting taken back, with the reason: the bill is Not posted again (and off its posting list). */
    public function undo(Request $request, string $bill): JsonResponse
    {
        // Taking a posting back is a correction (`transport.edit`), not an entry.
        $this->allow('transport.edit');
        $row = $this->bills([$bill])->first();
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        if ($row->posting_status !== 'POSTED') {
            throw ValidationException::withMessages(['reason' => __('transport.post.v.nothing_to_undo')]);
        }
        DB::table('tms_maintenance_bills')->where('id', $row->id)
            ->update(['posting_status' => 'NONE', 'posting_id' => null, 'posted_on' => null, 'posted_by' => null, 'updated_at' => now()]);
        $this->log([$row->id], 'POSTED_UNDONE', null, $row->posting_id, $reason);

        return ApiResponse::ok(['status' => 'NONE']);
    }

    /** A bill's posting history, newest first. */
    public function history(string $bill): JsonResponse
    {
        $this->allow('transport.view');
        $row = $this->bills([$bill])->first();
        $rows = DB::table('tms_bill_posting_logs as l')->leftJoin('users as u', 'u.id', '=', 'l.user_id')->leftJoin('tms_bill_postings as p', 'p.id', '=', 'l.posting_id')
            ->where('l.bill_id', $row->id)->orderByDesc('l.created_at')->orderByDesc('l.id')
            ->get(['l.action', 'l.on_date', 'l.note', 'l.created_at', 'u.name as by', 'p.posting_no'])
            ->map(fn ($l): array => ['action' => $l->action, 'on_date' => $l->on_date ? substr((string) $l->on_date, 0, 10) : null, 'note' => $l->note,
                'posting_no' => $l->posting_no, 'by' => $l->by, 'at' => TransportTime::field(CarbonImmutable::parse($l->created_at, 'UTC'))])->all();

        return ApiResponse::ok(['bill_no' => $row->bill_no, 'status' => $row->posting_status, 'rows' => $rows]);
    }

    /** The posting lists, newest first, each with its bills and amount. */
    public function lists(): JsonResponse
    {
        $this->allow('transport.view');
        $rows = DB::table('tms_bill_postings as p')->leftJoin('users as u', 'u.id', '=', 'p.created_by')->where('p.company_id', app(TenantContext::class)->companyId())
            ->orderByDesc('p.posted_on')->orderByDesc('p.posting_no')->limit(300)
            ->get(['p.id', 'p.posting_no', 'p.posted_on', 'p.note', 'u.name as by']);
        $counts = DB::table('tms_maintenance_bills')->whereIn('posting_id', $rows->pluck('id'))->groupBy('posting_id')
            ->selectRaw('posting_id, count(*) as bills, coalesce(sum(total_amount), 0) as amount')->get()->keyBy('posting_id');

        return ApiResponse::ok($rows->map(fn ($p): array => ['posting_no' => $p->posting_no, 'posted_on' => substr((string) $p->posted_on, 0, 10), 'note' => $p->note, 'by' => $p->by,
            'bills' => (int) ($counts[$p->id]->bills ?? 0), 'amount' => (string) ($counts[$p->id]->amount ?? '0')])->all());
    }

    /** One posting list with its bills — the sheet that goes with them. */
    public function show(string $no): JsonResponse
    {
        $this->allow('transport.view');
        $id = DB::table('tms_bill_postings')->where('company_id', app(TenantContext::class)->companyId())->where('posting_no', $no)->value('id');
        abort_if($id === null, 404);

        return ApiResponse::ok($this->sheet((string) $id));
    }

    /** @return array<string, mixed> */
    private function sheet(string $id): array
    {
        $p = DB::table('tms_bill_postings as p')->leftJoin('users as u', 'u.id', '=', 'p.created_by')->where('p.id', $id)->first(['p.posting_no', 'p.posted_on', 'p.note', 'u.name as by']);
        $bills = DB::table('tms_maintenance_bills as b')->join('tms_vehicles as v', 'v.id', '=', 'b.vehicle_id')->where('b.posting_id', $id)
            ->orderBy('v.reg_no')->orderBy('b.bill_date')
            ->get(['b.bill_no', 'b.bill_date', 'b.workshop_name', 'b.total_amount', 'v.reg_no', 'v.name as vehicle'])
            ->map(fn ($b): array => ['reg_no' => $b->reg_no, 'vehicle' => $b->vehicle, 'bill_no' => $b->bill_no, 'bill_date' => $b->bill_date ? substr((string) $b->bill_date, 0, 10) : null,
                'workshop' => trim((string) $b->workshop_name), 'amount' => (string) $b->total_amount])->all();

        return ['posting_no' => $p->posting_no, 'posted_on' => substr((string) $p->posted_on, 0, 10), 'note' => $p->note, 'by' => $p->by,
            'bills' => $bills, 'amount' => (string) round(array_sum(array_map(fn ($b) => (float) $b['amount'], $bills)), 2)];
    }

    /**
     * The company's closed bills by id — every one asked for must be there.
     *
     * @param  list<string>  $ids
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function bills(array $ids)
    {
        $rows = DB::table('tms_maintenance_bills')->where('company_id', app(TenantContext::class)->companyId())->where('status', 'CLOSED')->whereIn('id', array_unique($ids))
            ->get(['id', 'bill_no', 'posting_status', 'posting_id']);
        abort_if($rows->count() !== count(array_unique($ids)), 404);

        return $rows;
    }

    /** @param list<string> $ids */
    private function log(array $ids, string $action, ?string $on, ?string $posting, ?string $note): void
    {
        $company = app(TenantContext::class)->companyId();
        $user = $this->caller()->auditUserId();
        $now = now();
        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table('tms_bill_posting_logs')->insert(array_map(fn (string $id): array => ['id' => (string) Str::ulid(), 'company_id' => $company, 'bill_id' => $id,
                'action' => $action, 'on_date' => $on, 'posting_id' => $posting, 'note' => $note, 'user_id' => $user, 'created_at' => $now], $chunk));
        }
    }
}
