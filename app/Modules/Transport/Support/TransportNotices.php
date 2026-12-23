<?php

declare(strict_types=1);

namespace App\Modules\Transport\Support;

use App\Modules\Erp\Support\SheetNotices;
use App\Modules\Transport\Models\TmsMaintenanceBill;
use App\Modules\Transport\Models\TmsRequest;
use App\Modules\Transport\Models\TmsTrip;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who hears what in Transport (plan 39/01 §10.1): a new request reaches the
 * Transport admins; the requester hears when it is given a vehicle, refused
 * or its trip cancelled; a company driver with a login hears of the trip he
 * is given. In each person's own language.
 */
final class TransportNotices
{
    public static function newRequest(TmsRequest $request, ?string $actor): void
    {
        $where = self::where($request);
        SheetNotices::send(SheetNotices::workers('transport.manage'), 'TMS_REQUEST_NEW', fn () => [
            'no' => $request->request_no, 'by' => SheetNotices::name($actor), 'to' => $where,
            'when' => TransportTime::local($request->depart_at)->format('d/m/Y h:i A'), 'n' => $request->passengers,
        ], '/transport/requests?notice={notice}', 'INFO', $actor, 'tms_request', $request->id);
    }

    public static function assigned(TmsTrip $trip, ?string $actor): void
    {
        $vehicle = DB::table('tms_vehicles')->where('id', $trip->vehicle_id)->first(['reg_no', 'name']);
        $driver = DB::table('tms_drivers')->where('id', $trip->driver_id)->first(['name', 'phone', 'employee_id', 'user_id']);
        $when = TransportTime::local($trip->planned_start_at)->format('d/m/Y h:i A');
        foreach (TmsRequest::query()->where('trip_id', $trip->id)->get() as $request) {
            SheetNotices::send([$request->requested_by], 'TMS_REQUEST_ASSIGNED', fn () => [
                'no' => $request->request_no, 'vehicle' => $vehicle->reg_no.' ('.$vehicle->name.')', 'driver' => $driver->name, 'phone' => $driver->phone ?? '—', 'when' => $when,
            ], '/transport/my-requests?notice={notice}', 'INFO', $actor, 'tms_request', $request->id);
        }
        // The driver hears whom to pick up, where and when, and the phone to call (user, 2026-12-02).
        $who = TmsRequest::query()->where('trip_id', $trip->id)->orderBy('depart_at')->get()->map(function (TmsRequest $r) {
            $name = DB::table('tms_request_passengers')->where('request_id', $r->id)->orderBy('name')->pluck('name')->implode(', ')
                ?: (string) DB::table('users')->where('id', $r->requested_by)->value('name');

            return trim($name.' — '.TransportTime::local($r->depart_at)->format('h:i A').', '.$r->from_place.($r->contact_phone ? ' ('.$r->contact_phone.')' : ''));
        })->implode('; ');
        SheetNotices::send([TransportTime::userOfDriver($driver)], 'TMS_TRIP_ASSIGNED', fn () => [
            'trip' => $trip->trip_no, 'vehicle' => $vehicle->reg_no, 'to' => $trip->destination ?? '—', 'when' => $when, 'n' => $trip->passengers, 'who' => $who,
        ], '/transport/trips?notice={notice}', 'INFO', $actor, 'tms_trip', $trip->id);
    }

    /**
     * The driver accepted (TMS_TRIP_ACCEPTED) or started (TMS_TRIP_STARTED)
     * the trip: each person who asked for it hears, with his name and phone
     * (user, 2026-12-03).
     */
    public static function driverStep(TmsTrip $trip, string $event, ?string $actor): void
    {
        $vehicle = DB::table('tms_vehicles')->where('id', $trip->vehicle_id)->value('reg_no');
        $driver = DB::table('tms_drivers')->where('id', $trip->driver_id)->first(['name', 'phone']);
        foreach (TmsRequest::query()->where('trip_id', $trip->id)->whereIn('status', ['ASSIGNED', 'IN_PROGRESS'])->get() as $request) {
            SheetNotices::send([$request->requested_by], $event, fn () => [
                'no' => $request->request_no, 'vehicle' => (string) $vehicle, 'driver' => (string) $driver?->name, 'phone' => $driver?->phone ?? '—',
                'when' => TransportTime::local($request->depart_at)->format('d/m/Y h:i A'),
            ], '/transport/my-requests?notice={notice}', 'INFO', $actor, 'tms_request', $request->id);
        }
    }

    /** A breakdown reported (from a driver's phone, or opened as one): the Transport admins hear at once. */
    public static function breakdown(TmsMaintenanceBill $job, string $reg, ?string $actor): void
    {
        SheetNotices::send(SheetNotices::workers('transport.manage'), 'TMS_BREAKDOWN', fn () => [
            'no' => $job->job_no, 'vehicle' => $reg, 'problem' => mb_substr((string) $job->problem, 0, 120), 'by' => SheetNotices::name($actor),
        ], '/transport/maintenance?notice={notice}', 'WARNING', $actor, 'tms_maintenance', $job->id);
    }

    public static function refused(TmsRequest $request, string $event, ?string $actor): void
    {
        SheetNotices::send([$request->requested_by], $event, fn (string $locale) => [
            'no' => $request->request_no, 'reason' => $request->reason ?: '—', 'by' => SheetNotices::name($actor),
        ], '/transport/my-requests?notice={notice}', 'WARNING', $actor, 'tms_request', $request->id);
    }

    /**
     * Where a trip goes: its requests' destinations, each once — "NCL / HAL".
     *
     * @param  Collection<int, TmsRequest>  $requests
     */
    public static function destinations($requests): string
    {
        $ids = DB::table('tms_destinations')->whereIn('id', $requests->pluck('to_destination_id')->filter())->pluck('name', 'id');

        return $requests->map(fn (TmsRequest $r) => $r->to_destination_id ? (string) ($ids[$r->to_destination_id] ?? '') : trim((string) $r->to_place))
            ->filter()->unique(fn (string $v) => mb_strtolower($v))->implode(' / ');
    }

    /** "Factory → Chittagong Port (CFS)". */
    public static function where(TmsRequest $request): string
    {
        $name = fn (?string $id, ?string $place) => $id ? (string) DB::table('tms_destinations')->where('id', $id)->value('name') : ($place ?: __('transport.req.factory'));

        return $name($request->from_destination_id, $request->from_place).' → '.$name($request->to_destination_id, $request->to_place);
    }
}
