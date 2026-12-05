<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Http\Controllers\Api;

use App\Modules\Identity\Models\MailService;
use App\Modules\OrderSummary\Models\OsChange;
use App\Modules\OrderSummary\Models\OsMailSetting;
use App\Modules\OrderSummary\Models\OsOrder;
use App\Modules\OrderSummary\Support\MailDigest;
use App\Modules\OrderSummary\Support\MailTemplate;
use App\Modules\OrderSummary\Support\OrderEditDigestMail;
use App\Modules\OrderSummary\Support\Sheet;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Order Summary → Mail Schedule (AnnotechERP 32): whether the edit mail is
 * on, the times of day it goes (the factory's clock), which mail service
 * sends it, when it last went and how many edits are waiting; "Send now"
 * sends what is waiting without waiting for the next time.
 */
class MailSettingApiController extends ApiController
{
    private const MANAGE = 'ordersummary.mail.manage';

    public function show(): JsonResponse
    {
        $this->allow(self::MANAGE);
        $s = OsMailSetting::query()->first();
        $sheet = new Sheet($this->caller()->companyId);

        return ApiResponse::ok([
            'enabled' => (bool) $s?->enabled, 'times' => $s?->times ?? [], 'mail_service_id' => $s?->mail_service_id,
            'last_sent_at' => $s?->last_sent_at?->toIso8601String(), 'last_slot' => $s?->last_slot,
            'waiting' => OsChange::query()->where('kind', 'EDIT')->whereNull('mailed_at')->count(),
            // Every column may be mailed (user, 2026-12-05) but SSL and Last Update, which never change by themselves.
            'columns' => $sheet->columns->reject(fn ($c) => in_array($c->key, MailTemplate::NOT_MAILED, true))
                ->map(fn ($c) => ['value' => $c->key, 'label' => $c->label])->values()->all(),
            'heading_columns' => $sheet->columns->map(fn ($c) => ['value' => $c->key, 'label' => $c->label])->values()->all(),
            // What the orders may be grouped by: the dropdown columns (Department, Buyer, Brand…).
            'group_columns' => $sheet->columns->filter(fn ($c) => $c->type === 'dropdown')->map(fn ($c) => ['value' => $c->key, 'label' => $c->label])->values()->all(),
            'template' => MailTemplate::of($s), 'defaults' => MailTemplate::defaults(),
            'placeholders' => MailTemplate::PLACEHOLDERS['digest'], 'phrase_placeholders' => MailTemplate::PHRASE_PLACEHOLDERS, 'show' => MailTemplate::SHOW,
            'services' => MailService::query()->where('active', true)->orderByDesc('is_default')->orderBy('service_name')->get(['id', 'service_name', 'smtp_host', 'from_address', 'is_default'])
                ->map(fn ($m) => ['value' => $m->id, 'label' => trim("{$m->service_name} ({$m->from_address})").($m->is_default ? ' ★' : '')])->all(),
        ]);
    }

    public function save(Request $request): JsonResponse
    {
        $this->allow(self::MANAGE);
        $c = $this->caller()->companyId;
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'times' => ['present', 'array', 'max:24'], 'times.*' => ['distinct', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'mail_service_id' => ['nullable', Rule::exists('mail_services', 'id')->where('company_id', $c)],
            'template' => ['sometimes', 'array'],
        ], ['times.*.regex' => __('ordersummary.v.time')], __('ordersummary.mailset.attrs'));
        if ($data['enabled'] && $data['times'] === []) {
            return response()->json(['success' => false, 'message' => __('ordersummary.v.times_needed'), 'errors' => ['times' => [__('ordersummary.v.times_needed')]]], 422);
        }
        $times = array_values(array_unique($data['times']));
        sort($times);
        $s = OsMailSetting::query()->firstOrNew(['company_id' => $c]);
        // A time already past today is not sent today when it is first added.
        $slot = now('Asia/Dhaka')->format('Y-m-d').' '.(collect($times)->filter(fn ($t) => $t <= now('Asia/Dhaka')->format('H:i'))->last() ?? '');
        $s->fill(['enabled' => $data['enabled'], 'times' => $times, 'mail_service_id' => $data['mail_service_id'] ?? null, 'updated_by' => $this->caller()->auditUserId()]
            + (array_key_exists('template', $data) ? ['templates' => ['digest' => MailTemplate::clean((array) $data['template'], 'digest', (new Sheet($c))->columns->pluck('key')->all())]] : []));
        if (! $s->exists || $s->isDirty('times')) {
            $s->last_slot = trim($slot);
        }
        $s->save();

        return ApiResponse::ok(['saved' => true]);
    }

    /** A template as the mail would look, on the latest edits (or a made-up one when there are none yet). */
    public function preview(Request $request): JsonResponse
    {
        $this->allow(self::MANAGE);
        [$subject, $html] = $this->sample($request);

        return ApiResponse::ok(['subject' => $subject, 'html' => $html]);
    }

    /** The preview sent to the admin's own address, through the chosen mail service. */
    public function test(Request $request): JsonResponse
    {
        $this->allow(self::MANAGE);
        $email = $this->caller()->user?->email;
        $c = $this->caller()->companyId;
        $s = OsMailSetting::query()->first();
        $service = MailService::query()->where('company_id', $c)->where('active', true)
            ->when($request->input('mail_service_id') ?: $s?->mail_service_id, fn ($q, $id) => $q->whereKey($id), fn ($q) => $q->orderByDesc('is_default'))->first();
        if (! $service) {
            return response()->json(['success' => false, 'message' => __('ordersummary.mailset.no_service')], 422);
        }
        if (! $email) {
            return response()->json(['success' => false, 'message' => __('ordersummary.mailtpl.no_email')], 422);
        }
        [$subject, $html] = $this->sample($request);
        try {
            MailDigest::mailer($service)->to($email)->send(new OrderEditDigestMail($html, $service, 1, $subject));
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => __('ordersummary.mailset.failed', ['error' => $e->getMessage()])], 422);
        }

        return ApiResponse::ok(['email' => $email]);
    }

    /** @return array{0: string, 1: string} */
    private function sample(Request $request): array
    {
        $c = $this->caller()->companyId;
        $data = $request->validate(['template' => ['present', 'array']]);
        $sheet = new Sheet($c);
        $t = MailTemplate::clean($data['template'], 'digest', $sheet->columns->pluck('key')->all());
        $changes = OsChange::query()->where('kind', 'EDIT')->whereNotNull('column_key')
            ->when($t['columns'] !== [], fn ($q) => $q->whereIn('column_key', $t['columns']))->latest('changed_at')->limit(200)->get();
        // The latest edits of six orders, a few cells each: enough to show the groups.
        $ids = $changes->pluck('order_id')->unique()->take(6);
        $rows = $changes->whereIn('order_id', $ids)->groupBy('order_id')->flatMap(fn ($g) => $g->take(4))->values();
        if ($rows->isEmpty()) {
            $o = OsOrder::query()->orderByDesc('serial_no')->first();
            $rows = collect([(object) ['order_id' => $o?->id, 'column_key' => 'remarks', 'old_value' => 'Old remark', 'new_value' => 'New remark', 'changed_by' => $this->caller()->auditUserId(), 'changed_at' => now()]]);
        }
        $orders = OsOrder::withTrashed()->whereKey($rows->pluck('order_id')->filter()->unique())->get()->keyBy('id');
        $users = DB::table('users')->pluck('name', 'id');
        $me = (string) ($this->caller()->user?->name ?? '');

        return MailTemplate::render($t, $rows, $orders, $sheet, $users, ['name' => $me, 'company' => MailTemplate::company($c)]);
    }

    /** Send what is waiting now. */
    public function sendNow(): JsonResponse
    {
        $this->allow(self::MANAGE);
        try {
            $result = MailDigest::run($this->caller()->companyId, CarbonImmutable::now(), true);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => __('ordersummary.mailset.failed', ['error' => $e->getMessage()])], 422);
        }
        if (($result['skipped'] ?? null) === 'no_mail_service') {
            return response()->json(['success' => false, 'message' => __('ordersummary.mailset.no_service')], 422);
        }

        return ApiResponse::ok($result);
    }
}
