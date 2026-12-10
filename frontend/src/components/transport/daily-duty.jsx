"use client";

import { useState, useTransition } from "react";
import { ChevronLeft, ChevronRight, Flag, Pencil, Play } from "lucide-react";
import { cn } from "@/lib/utils";
import { DatePicker } from "@/components/ui/date-picker";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { Checkbox } from "@/components/ui/checkbox";
import { Modal } from "@/components/ui/modal";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { duties as loadDuties, dutyEnd, dutyStart } from "@/app/(app)/transport/[screen]/actions";
import { PhotoInput } from "./photo-input";
import { TimesDialog } from "./corrections";
import { hm, localNow, money, when } from "./shared";

/** "2026-12-05" moved by `days`. */
function shift(day, days) {
  const [y, m, d] = day.split("-").map(Number);
  const date = new Date(y, m - 1, d + days);
  const pad = (n) => String(n).padStart(2, "0");
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/** An odometer photo as a small thumbnail; it opens large in a preview. */
function Thumb({ url, label, onOpen }) {
  if (!url) return <span className="text-foreground-subtle">—</span>;
  return (
    <button type="button" onClick={onOpen} className="block overflow-hidden rounded border border-border hover:ring-2 hover:ring-brand/40" aria-label={label}>
      {/* eslint-disable-next-line @next/next/no-img-element */}
      <img src={url} alt={label} className="size-10 object-cover" />
    </button>
  );
}

/**
 * Transport → Daily Duty (AnnotechERP 39, step 2; user, 2026-12-02). A rental
 * vehicle's driver starts his day with the odometer and its photo and ends it
 * the same way; the requests he carries in between have no km of their own.
 * The day's list: every rental vehicle — not begun, on duty or done — with
 * its driver (another one when he is absent), the km, hours, OT and holiday
 * pay worked out at the end, both photos, and the day's trips.
 *
 * @param {{ initial: object, drivers: object[], canRun: boolean }} props
 */
function DailyDuty({ initial, drivers, canRun, canManage = false }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [data, setData] = useState(initial);
  const [day, setDay] = useState(initial.date);
  const [step, setStep] = useState(null); // {kind: "start"|"end", vehicle?, duty?, km, photo_id, at, alternative, driver_id}
  const [preview, setPreview] = useState(null); // {url, title}
  const [fixing, setFixing] = useState(null); // an ended day being corrected
  const [busy, startTransition] = useTransition();

  function go(next) {
    if (!next) return;
    setDay(next);
    startTransition(async () => {
      const result = await loadDuties(next);
      if (result.status === "ok") setData(result.data);
      else toast.add({ title: result.message, type: "danger" });
    });
  }

  function run() {
    startTransition(async () => {
      const payload = { km: step.km, photo_id: step.photo_id, at: step.at };
      const result =
        step.kind === "start"
          ? await dutyStart({ ...payload, vehicle_id: step.vehicle.id, driver_id: step.alternative ? step.driver_id : undefined })
          : await dutyEnd(step.duty.id, payload);
      if (result.status !== "ok") {
        toast.add({ title: Object.values(result.errors ?? {})[0]?.[0] ?? result.message, type: "danger" });
        return;
      }
      toast.add({ title: t(step.kind === "start" ? "duty.started" : "duty.ended", { vehicle: step.vehicle?.reg_no ?? step.duty.reg_no }), type: "success" });
      setStep(null);
      go(day);
    });
  }

  const byVehicle = Object.fromEntries(data.rows.map((d) => [d.vehicle_id, d]));
  const cards = [
    [t("duty.vehicles"), data.vehicles.length],
    [t("duty.on_duty"), data.rows.filter((d) => d.status === "OPEN").length],
    [t("duty.closed"), data.rows.filter((d) => d.status === "CLOSED").length],
    [t("duty.km"), data.rows.reduce((n, d) => n + Number(d.distance_km ?? 0), 0).toLocaleString("en-US")],
    [t("duty.pay"), money(data.rows.reduce((n, d) => n + Number(d.pay_total ?? 0), 0))],
  ];

  return (
    <div className={cn("flex flex-col gap-4 transition-opacity", busy && "opacity-70")} aria-busy={busy || undefined}>
      <section className="flex flex-wrap items-end gap-3 rounded-lg border border-border bg-surface p-4">
        <Button variant="outline" size="icon" onClick={() => go(shift(day, -1))} aria-label={t("sched.prev")}>
          <ChevronLeft />
        </Button>
        <label className="flex w-48 flex-col gap-1.5 text-[13px] font-semibold">
          {t("sched.date")}
          <DatePicker value={day} onChange={go} />
        </label>
        <Button variant="outline" size="icon" onClick={() => go(shift(day, 1))} aria-label={t("sched.next")}>
          <ChevronRight />
        </Button>
        <p className="ml-auto max-w-xl text-sm text-foreground-muted">{t("duty.hint")}</p>
      </section>

      <div className="grid gap-3 sm:grid-cols-5">
        {cards.map(([label, value]) => (
          <div key={label} className="rounded-lg border border-border bg-surface px-4 py-3">
            <p className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{label}</p>
            <p className="mt-1 text-xl font-semibold tabular-nums">{value}</p>
          </div>
        ))}
      </div>

      <section className="overflow-x-auto rounded-lg border border-border bg-surface">
        <table className="w-full min-w-[1100px] text-sm">
          <thead className="bg-brand text-left text-[13px] font-semibold text-white">
            <tr>
              <th className="px-4 py-3">{t("f.vehicle")}</th>
              <th className="px-4 py-3">{t("f.driver")}</th>
              <th className="px-4 py-3">{t("duty.start")}</th>
              <th className="px-4 py-3">{t("trip.f.start_photo")}</th>
              <th className="px-4 py-3">{t("duty.end")}</th>
              <th className="px-4 py-3">{t("trip.f.end_photo")}</th>
              <th className="px-4 py-3 text-right">{t("trip.f.distance")}</th>
              <th className="px-4 py-3">{t("duty.work")}</th>
              <th className="px-4 py-3 text-right">{t("trip.f.pay_total")}</th>
              <th className="px-4 py-3">{t("trip.requests")}</th>
              <th className="px-4 py-3 text-right" />
            </tr>
          </thead>
          <tbody>
            {data.vehicles.length === 0 ? (
              <tr>
                <td colSpan={11} className="px-4 py-8 text-center text-foreground-muted">
                  {t("duty.no_rental")}
                </td>
              </tr>
            ) : null}
            {data.vehicles.map((v) => {
              const d = byVehicle[v.id];
              return (
                <tr key={v.id} className="border-b border-border last:border-0 align-top">
                  <td className="px-4 py-3">
                    <p className="font-mono text-[13px]">{v.reg_no}</p>
                    <p className="text-xs text-foreground-muted">{v.name}</p>
                  </td>
                  <td className="px-4 py-3">{d?.driver ?? v.driver ?? <span className="text-warning">{t("trip.no_own_driver")}</span>}</td>
                  <td className="px-4 py-3">
                    {d ? (
                      <span className="flex flex-col">
                        <span>{hm(d.started_at)}</span>
                        <span className="text-xs text-foreground-muted tabular-nums">{Number(d.start_km).toLocaleString("en-US")} km</span>
                      </span>
                    ) : (
                      "—"
                    )}
                  </td>
                  <td className="px-4 py-3">
                    <Thumb url={d?.start_photo} label={t("trip.f.start_photo")} onOpen={() => setPreview({ url: d.start_photo, title: `${v.reg_no} — ${t("trip.f.start_photo")} · ${Number(d.start_km).toLocaleString("en-US")} km` })} />
                  </td>
                  <td className="px-4 py-3">
                    {d?.ended_at ? (
                      <span className="flex flex-col">
                        <span>{hm(d.ended_at)}</span>
                        <span className="text-xs text-foreground-muted tabular-nums">{Number(d.end_km).toLocaleString("en-US")} km</span>
                      </span>
                    ) : d ? (
                      <span className="text-warning">{t("duty.on_duty")}</span>
                    ) : (
                      "—"
                    )}
                  </td>
                  <td className="px-4 py-3">
                    <Thumb url={d?.end_photo} label={t("trip.f.end_photo")} onOpen={() => setPreview({ url: d.end_photo, title: `${v.reg_no} — ${t("trip.f.end_photo")} · ${Number(d.end_km).toLocaleString("en-US")} km` })} />
                  </td>
                  <td className="px-4 py-3 text-right tabular-nums">{d?.distance_km ?? "—"}</td>
                  <td className="px-4 py-3 text-xs">
                    {d?.status === "CLOSED" ? (
                      <>
                        <p>{t("duty.hours", { h: d.duty_hours ?? 0 })}</p>
                        <p>{t("duty.ot", { h: d.ot_hours ?? 0, amount: money(d.ot_amount) })}</p>
                        {d.holiday ? <p>{t("duty.holiday_pay", { amount: money(d.holiday_bill) })}</p> : null}
                        {d.no_setting ? <p className="text-warning">{t("trip.no_setting")}</p> : null}
                      </>
                    ) : (
                      "—"
                    )}
                  </td>
                  <td className="px-4 py-3 text-right font-semibold tabular-nums">{d?.status === "CLOSED" ? money(d.pay_total) : "—"}</td>
                  <td className="px-4 py-3 text-xs text-foreground-muted">{d?.trips?.length ? d.trips.join(", ") : "—"}</td>
                  <td className="px-4 py-3 text-right">
                    {canRun && !d && v.status === "AVAILABLE" ? (
                      <Button size="sm" onClick={() => setStep({ kind: "start", vehicle: v, km: "", photo_id: null, at: localNow(), alternative: !v.driver_id, driver_id: "" })}>
                        <Play /> {t("duty.start_btn")}
                      </Button>
                    ) : null}
                    {canRun && d?.status === "OPEN" ? (
                      <Button size="sm" onClick={() => setStep({ kind: "end", duty: d, km: "", photo_id: null, at: localNow() })}>
                        <Flag /> {t("duty.end_btn")}
                      </Button>
                    ) : null}
                    {canManage && d?.status === "CLOSED" ? (
                      <Button size="sm" variant="outline" onClick={() => setFixing({ ...d, reg_no: v.reg_no })}>
                        <Pencil /> {t("fix.edit")}
                      </Button>
                    ) : null}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </section>

      {fixing ? (
        <TimesDialog
          entity="DUTY"
          row={fixing}
          withKm
          onClose={() => setFixing(null)}
          onDone={() => {
            setFixing(null);
            go(day);
          }}
        />
      ) : null}

      {preview ? (
        <Modal open onOpenChange={(next) => !next && setPreview(null)} title={preview.title} className="max-w-3xl">
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src={preview.url} alt={preview.title} className="max-h-[75vh] w-full rounded-md object-contain" />
        </Modal>
      ) : null}

      {step ? (
        <Modal
          open
          onOpenChange={(next) => !next && setStep(null)}
          title={t(step.kind === "start" ? "duty.start_title" : "duty.end_title", { vehicle: step.vehicle?.reg_no ?? step.duty.reg_no })}
        >
          <div className="flex flex-col gap-3">
            {step.kind === "start" ? (
              <>
                <p className="text-sm text-foreground-muted">
                  {step.vehicle.name} · {t("f.driver")}: {step.vehicle.driver ?? t("trip.no_own_driver")}
                  {step.vehicle.odometer_km !== null ? ` · ${t("duty.last_km", { km: Number(step.vehicle.odometer_km).toLocaleString("en-US") })}` : ""}
                </p>
                {step.vehicle.driver_id ? (
                  <label className="flex items-center gap-2 text-sm">
                    <Checkbox checked={step.alternative} onCheckedChange={(c) => setStep((s) => ({ ...s, alternative: c === true }))} />
                    {t("trip.alternative")}
                  </label>
                ) : null}
                {step.alternative ? (
                  <label className="flex flex-col gap-1.5 text-sm font-semibold">
                    {t("trip.alt_driver")} *
                    <Select
                      value={step.driver_id}
                      onValueChange={(v) => setStep((s) => ({ ...s, driver_id: v }))}
                      options={drivers.map((d) => ({ value: d.id, label: `${d.name} (${t(`opt.driver_type.${d.driver_type}`)})` }))}
                      placeholder={t("trip.pick_driver")}
                    />
                  </label>
                ) : null}
              </>
            ) : (
              <p className="text-sm text-foreground-muted">
                {step.duty.driver} · {t("trip.started_at_km", { km: Number(step.duty.start_km).toLocaleString("en-US") })} · {when(step.duty.started_at)}
              </p>
            )}
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t(step.kind === "start" ? "trip.f.start_km" : "trip.f.end_km")} *
              <Input type="number" value={step.km} onChange={(e) => setStep((s) => ({ ...s, km: e.target.value }))} autoFocus />
            </label>
            <PhotoInput label={t("photo.odometer")} value={step.photo_id} onChange={(id) => setStep((s) => ({ ...s, photo_id: id }))} />
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t(step.kind === "start" ? "trip.f.started_at" : "trip.f.ended_at")}
              <Input type="datetime-local" value={step.at} onChange={(e) => setStep((s) => ({ ...s, at: e.target.value }))} />
            </label>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setStep(null)}>
                {t("bill.close")}
              </Button>
              <Button onClick={run} disabled={busy || step.km === "" || !step.photo_id || (step.kind === "start" && step.alternative && !step.driver_id)}>
                {t(step.kind === "start" ? "duty.start_btn" : "duty.end_btn")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}
    </div>
  );
}

export { DailyDuty };
