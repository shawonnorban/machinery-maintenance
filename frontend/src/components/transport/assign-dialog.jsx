"use client";

import { useEffect, useMemo, useState, useTransition } from "react";
import { AlertTriangle, CheckCircle2, XCircle } from "lucide-react";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { Checkbox } from "@/components/ui/checkbox";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { assignTrip, tripCheck, updateTrip } from "@/app/(app)/transport/[screen]/actions";
import { when } from "./shared";
import { quiet } from "@/lib/busy";

/**
 * Give a vehicle (AnnotechERP 39, step 2; user, 2026-12-02): approve a
 * waiting request — with any other waiting request of the same day ticked
 * in, as one trip, each picked up at its own point and going to its own
 * place — or change a scheduled trip. The vehicle's own driver goes with it;
 * another is picked only when he is absent. There is no leave or back-by
 * time: the trip starts at the first request's time and nobody can say when
 * it returns. Every change is checked at once — what stops it in red (seats,
 * in maintenance, no driver), what only warns in amber (papers, licence).
 * Saving with warnings asks once more and keeps them on the trip.
 *
 * @param {{ request?: object, also?: string[], pending?: object[], trip?: object, options: {vehicles: object[], drivers: object[]}, onClose: () => void, onDone: () => void }} props
 */
function AssignDialog({ request, also = [], pending = [], trip, options, onClose, onDone }) {
  const t = useT("transport");
  const toast = useToastManager();
  const editing = Boolean(trip);
  // Waiting requests that may ride along: the same day — those going to the same place first, then by time.
  const mates = useMemo(
    () =>
      request
        ? pending
            .filter((r) => r.request_no !== request.request_no && r.depart_day === request.depart_day)
            .sort((a, b) => Number(b.to_key === request.to_key) - Number(a.to_key === request.to_key) || a.depart_at.localeCompare(b.depart_at))
        : [],
    [request, pending],
  );
  // `also`: the requests ticked together on the list (user, 2026-12-03: several people, one vehicle) — already in.
  const [picked, setPicked] = useState(() => new Set(request ? [request.request_no, ...also] : []));
  const chosen = request ? [request, ...mates].filter((r) => picked.has(r.request_no)) : [];
  const passengers = editing ? trip.passengers : chosen.reduce((n, r) => n + Number(r.passengers || 0), 0);
  const start = editing ? trip.planned_start_at : chosen.map((r) => r.depart_at).sort()[0];
  const [form, setForm] = useState(() => ({ vehicle_id: trip?.vehicle_id ?? "", remarks: trip?.remarks ?? "" }));
  const vehicle = options.vehicles.find((v) => v.id === form.vehicle_id);
  const ownDriver = options.drivers.find((d) => d.id === vehicle?.driver_id);
  // An alternative driver only when the vehicle's own is absent (or it has none).
  const [alternative, setAlternative] = useState(() => Boolean(trip && trip.driver_id && trip.driver_id !== options.vehicles.find((v) => v.id === trip.vehicle_id)?.driver_id));
  const [altDriver, setAltDriver] = useState(() => (alternative ? (trip?.driver_id ?? "") : ""));
  const driverId = alternative || !ownDriver ? altDriver : ownDriver?.id;
  const [check, setCheck] = useState(null);
  const [confirming, setConfirming] = useState(null);
  const [errors, setErrors] = useState({});
  const [busy, startTransition] = useTransition();
  const touch = () => setConfirming(null);

  // The check, a moment after the last change.
  useEffect(() => {
    if (!form.vehicle_id || !start) return undefined;
    const timer = setTimeout(async () => {
      const result = await quiet(() => tripCheck({ vehicle_id: form.vehicle_id, driver_id: driverId || undefined, planned_start_at: start, passengers })); // a check while typing: no "Please Wait"
      setCheck(result.status === "ok" ? result.data : null);
    }, 300);
    return () => clearTimeout(timer);
  }, [form.vehicle_id, driverId, start, passengers]);

  function toggle(no, on) {
    touch();
    setPicked((current) => {
      const next = new Set(current);
      if (on) next.add(no);
      else next.delete(no);
      return next;
    });
  }

  function save(confirm = false) {
    setErrors({});
    startTransition(async () => {
      const payload = { vehicle_id: form.vehicle_id, driver_id: alternative || !ownDriver ? altDriver || undefined : undefined, remarks: form.remarks, confirm };
      const result = editing ? await updateTrip(trip.trip_no, payload) : await assignTrip({ ...payload, request_nos: [...picked] });
      if (result.status !== "ok") {
        setErrors(result.errors ?? {});
        toast.add({ title: Object.values(result.errors ?? {})[0]?.[0] ?? result.message, type: "danger" });
        return;
      }
      if (result.data?.needs_confirm) {
        setConfirming(result.data.warnings);
        return;
      }
      toast.add({ title: editing ? t("trip.saved") : t("trip.assigned", { no: result.data.trip_no }), type: "success" });
      onDone();
    });
  }

  const vehicles = options.vehicles
    .filter((v) => v.status === "AVAILABLE" || v.id === form.vehicle_id)
    .map((v) => ({
      value: v.id,
      label: `${v.reg_no} — ${v.name}${v.seats ? ` · ${t("trip.seats", { n: v.seats })}` : ""} · ${t(`opt.ownership.${v.ownership}`)}`,
    }));
  const drivers = options.drivers.map((d) => ({ value: d.id, label: `${d.name} (${t(`opt.driver_type.${d.driver_type}`)})` }));
  const blockers = Object.values(check?.errors ?? {});
  const fieldError = (key) => errors[key]?.[0] ?? check?.errors?.[key];

  return (
    <Modal open onOpenChange={(next) => !next && onClose()} title={editing ? t("trip.edit_title", { no: trip.trip_no }) : t("trip.assign_title")} className="max-w-3xl">
      <div className="flex flex-col gap-4">
        {request ? (
          <section className="rounded-md border border-border">
            <p className="border-b border-border bg-surface-muted px-3 py-2 text-xs font-semibold tracking-wide text-foreground-muted uppercase">{t("trip.requests")}</p>
            {[request, ...mates].map((r) => (
              <label key={r.request_no} className="flex cursor-pointer items-start gap-3 border-b border-border px-3 py-2 last:border-0">
                <Checkbox checked={picked.has(r.request_no)} disabled={r.request_no === request.request_no} onCheckedChange={(c) => toggle(r.request_no, c === true)} />
                <span className="flex min-w-0 flex-col text-sm">
                  <span className="font-medium">
                    <span className="font-mono">{r.request_no}</span> · {r.route}
                  </span>
                  <span className="text-foreground-muted">
                    {when(r.depart_at)} · {t("trip.people", { n: r.passengers })} · {r.requested_by}
                    {r.contact_phone ? ` · ${r.contact_phone}` : ""}
                  </span>
                </span>
              </label>
            ))}
            {mates.length ? <p className="px-3 py-2 text-xs text-foreground-muted">{t("trip.merge_hint")}</p> : null}
          </section>
        ) : null}

        <div className="grid gap-4 sm:grid-cols-2">
          <label className="flex flex-col gap-1.5 text-sm font-semibold">
            {t("f.vehicle")} *
            <Select
              value={form.vehicle_id}
              onValueChange={(v) => {
                touch();
                setForm((f) => ({ ...f, vehicle_id: v }));
              }}
              options={vehicles}
              placeholder={t("trip.pick_vehicle")}
              aria-label={t("f.vehicle")}
            />
            {fieldError("vehicle_id") ? <span className="text-xs font-normal text-danger">{fieldError("vehicle_id")}</span> : null}
          </label>
          <div className="flex flex-col gap-1.5 text-sm font-semibold">
            {t("f.driver")}
            <p className="flex h-9 items-center rounded-sm border border-border bg-surface-muted px-3 font-normal">
              {ownDriver ? `${ownDriver.name}${ownDriver.phone ? ` · ${ownDriver.phone}` : ""}` : form.vehicle_id ? t("trip.no_own_driver") : "—"}
            </p>
            {ownDriver ? (
              <label className="flex items-center gap-2 text-xs font-normal">
                <Checkbox
                  checked={alternative}
                  onCheckedChange={(c) => {
                    touch();
                    setAlternative(c === true);
                  }}
                />
                {t("trip.alternative")}
              </label>
            ) : null}
          </div>
          {alternative || (form.vehicle_id && !ownDriver) ? (
            <label className="flex flex-col gap-1.5 text-sm font-semibold sm:col-span-2">
              {t("trip.alt_driver")} *
              <Select
                value={altDriver}
                onValueChange={(v) => {
                  touch();
                  setAltDriver(v);
                }}
                options={drivers}
                placeholder={t("trip.pick_driver")}
                aria-label={t("trip.alt_driver")}
              />
              {fieldError("driver_id") ? <span className="text-xs font-normal text-danger">{fieldError("driver_id")}</span> : null}
            </label>
          ) : null}
          <label className="flex flex-col gap-1.5 text-sm font-semibold sm:col-span-2">
            {t("f.remarks")}
            <Input value={form.remarks ?? ""} onChange={(e) => setForm((f) => ({ ...f, remarks: e.target.value }))} aria-label={t("f.remarks")} />
          </label>
        </div>

        <p className="text-sm text-foreground-muted">
          {t("trip.leaves_at", { when: when(start) })} · {t("trip.passengers_total", { n: passengers })}
          {vehicle?.ownership === "RENTAL" ? ` · ${t("trip.by_day_hint")}` : ""}
        </p>

        {confirming ? (
          <div className="rounded-md border border-warning bg-warning-subtle p-3 text-sm">
            <p className="font-semibold text-warning">{t("trip.confirm_title")}</p>
            <ul className="mt-1 list-disc pl-5">
              {confirming.map((w) => (
                <li key={w}>{w}</li>
              ))}
            </ul>
          </div>
        ) : check ? (
          <div className="flex flex-col gap-1.5 rounded-md border border-border p-3 text-sm">
            {blockers.map((e) => (
              <p key={e} className="flex items-start gap-2 text-danger">
                <XCircle className="mt-0.5 size-4 shrink-0" /> {e}
              </p>
            ))}
            {(check.warnings ?? []).map((w) => (
              <p key={w} className="flex items-start gap-2 text-warning">
                <AlertTriangle className="mt-0.5 size-4 shrink-0" /> {w}
              </p>
            ))}
            {blockers.length === 0 && (check.warnings ?? []).length === 0 ? (
              <p className="flex items-center gap-2 text-success">
                <CheckCircle2 className="size-4" /> {t("trip.all_clear")}
              </p>
            ) : null}
          </div>
        ) : null}

        <div className="flex justify-end gap-2">
          <Button variant="outline" onClick={onClose}>
            {t("bill.close")}
          </Button>
          {confirming ? (
            <Button onClick={() => save(true)} disabled={busy}>
              {t("trip.go_ahead")}
            </Button>
          ) : (
            <Button onClick={() => save(false)} disabled={busy || !form.vehicle_id || !driverId || blockers.length > 0}>
              {editing ? t("save") : t("trip.assign")}
            </Button>
          )}
        </div>
      </div>
    </Modal>
  );
}

export { AssignDialog };
