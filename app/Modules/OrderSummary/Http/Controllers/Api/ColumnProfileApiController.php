<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Http\Controllers\Api;

use App\Modules\DevSample\Support\DsSheet;
use App\Modules\OrderSummary\Models\OsColumnProfile;
use App\Modules\OrderSummary\Models\OsColumnProfileUser;
use App\Modules\OrderSummary\Support\ColumnProfiles;
use App\Modules\OrderSummary\Support\Sheet;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Setup → Column Access, for Order Summary (`os`) and Dev Sample Status
 * (`ds`) (user, 2026-12-05): the profiles — groups and columns hidden,
 * view-only or editable — and who holds each. Kept by whoever sets that
 * sheet's columns up; profiles are given to people in Merchandising Team.
 */
class ColumnProfileApiController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $sheet = $this->sheetOf($request);
        $this->allow(ColumnProfiles::SHEETS[$sheet].'.columns.manage');
        $s = $this->sheet($sheet);
        $holders = OsColumnProfileUser::query()->where('sheet', $sheet)->get(['user_id', 'profile_id'])->groupBy('profile_id');
        $names = DB::table('users')->whereIn('id', $holders->flatten()->pluck('user_id'))->pluck('name', 'id');
        $byGroup = $s->columns->groupBy('group_id');

        return ApiResponse::ok([
            'sheet' => $sheet,
            'groups' => $s->groups->map(fn ($g) => [
                'code' => $g->code, 'name' => $g->name,
                'columns' => ($byGroup[$g->id] ?? collect())->map(fn ($c) => ['key' => $c->key, 'label' => $c->label, 'worked' => (bool) ($c->formula || $c->type === 'system'), 'reads' => $s->formulas->refs($c->key)])->values()->all(),
            ])->filter(fn ($g) => $g['columns'] !== [])->values()->all(),
            'profiles' => OsColumnProfile::query()->where('sheet', $sheet)->orderBy('name')->get()->map(fn (OsColumnProfile $p) => [
                'id' => $p->id, 'name' => $p->name, 'grants' => ['groups' => (object) ($p->grants['groups'] ?? []), 'columns' => (object) ($p->grants['columns'] ?? [])],
                'users' => ($holders[$p->id] ?? collect())->map(fn ($h) => ['id' => $h->user_id, 'name' => $names[$h->user_id] ?? '—'])->values()->all(),
            ])->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $sheet = $this->sheetOf($request);
        $this->allow(ColumnProfiles::SHEETS[$sheet].'.columns.manage');

        return ApiResponse::created(['id' => $this->save($request, $sheet, null)->id]);
    }

    public function update(Request $request, string $profile): JsonResponse
    {
        $row = OsColumnProfile::query()->findOrFail($profile);
        $this->allow(ColumnProfiles::SHEETS[$row->sheet].'.columns.manage');

        return ApiResponse::ok(['id' => $this->save($request, $row->sheet, $row)->id]);
    }

    /** A profile goes; whoever held it is back on the role grants. */
    public function destroy(string $profile): JsonResponse
    {
        $row = OsColumnProfile::query()->findOrFail($profile);
        $this->allow(ColumnProfiles::SHEETS[$row->sheet].'.columns.manage');
        $row->delete();

        return ApiResponse::ok(['deleted' => true]);
    }

    private function save(Request $request, string $sheet, ?OsColumnProfile $row): OsColumnProfile
    {
        $c = $this->caller()->companyId;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('os_column_profiles', 'name')->where('company_id', $c)->where('sheet', $sheet)->ignore($row?->id)],
            'grants' => ['present', 'array'], 'grants.groups' => ['sometimes', 'array'], 'grants.columns' => ['sometimes', 'array'],
        ], [], __('ordersummary.cprof.attrs'));
        $s = $this->sheet($sheet);
        $p = $row ?? new OsColumnProfile(['sheet' => $sheet]);
        $p->fill([
            'name' => trim($data['name']), 'updated_by' => $this->caller()->auditUserId(),
            'grants' => ColumnProfiles::clean($data['grants'], $s->groups->pluck('code')->filter()->values()->all(), $s->columns->pluck('key')->all()),
        ])->save();

        return $p;
    }

    private function sheetOf(Request $request): string
    {
        return $request->validate(['sheet' => ['required', Rule::in(array_keys(ColumnProfiles::SHEETS))]])['sheet'];
    }

    private function sheet(string $sheet): Sheet|DsSheet
    {
        return $sheet === 'ds' ? new DsSheet($this->caller()->companyId) : new Sheet($this->caller()->companyId);
    }
}
