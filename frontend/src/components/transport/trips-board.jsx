"use client";

import { useState, useTransition } from "react";
import { AlertTriangle, Copy, Eye, Flag, Pencil, Phone, Play, Plus, Trash2 } from "lucide-react";
import { RecordsGrid } from "@/components/erp/records-grid";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { tripExpense, tripExpenseRemove, tripNoShow, tripShow, tripStep, tripsList } from "@/app/(app)/transport/[screen]/actions";
import { AssignDialog } from "./assign-dialog";
import { TimesDialog } from "./corrections";
import { PhotoInput } from "./photo-input";
import { TRIP_TONES, hm, localNow, money, when } from "./shared";

const STATUSES = ["SCHEDULED", "STARTED", "COMPLETED", "CANCELLED"];
const PILL = { success: "bg-success-subtle text-success", warning: "bg-warning-subtle text-warning", info: "bg-info-subtle text-info", muted: "bg-surface-muted text-foreground-muted" };
const Pill = ({ tone, children }) => <span className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold ${PILL[tone] ?? PILL.muted}`}>{children}</span>;
const EXPENSES = ["TOLL", "PARKING", "FERRY", "FUEL", "OTHER"];

/**
 * Transport → Trips (AnnotechERP 39, step 2; plan §10.1, §10.6). Running
 * trips first, then scheduled, then the rest. Start and End ask the
 * odometer (and the time, now by default); Open shows a trip whole — its
 * requests (a no-show takes one off), the costs on the road, the warnings it
 * was given with, and once ended the driver's duty hours, night bill,
 * holiday bill and OT under his type's setting. The admin also edits or
 * cancels a scheduled trip; a driver (`transport.trip`) sees and runs only
 * his own.
 *
 * @param {{ initial: object[], options: {vehicles: object[], drivers: object[]}, canManage: boolean, canApprove?: boolean, canEdit?: boolean }} props
 */
function TripsBoard({ initial, options, canManage, canApprove = false, canEdit = false }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [rows, setRows] = useState(initial);
  const [open, setOpen] = useState(null);
  const [fixing, setFixing] = useState(null); // an ended trip being corrected
  const [step, setStep] = useState(null); // {trip, kind: "start"|"complete", km, at}
  const [editing, setEditing] = useState(null);
  const [cancelling, setCancelling] = useState(null);
  const [reason, setReason] = useState("");
  const [cost, setCost] = useState({ kind: "TOLL", amount: "", note: "" });
  const [pending, startTransition] = useTransition();
  const status = Object.fromEntries(STATUSES.map((s) => [s, t(`trip.status.${s}`)]));

  const fail = (result) => toast.add({ title: Object.values(result.errors ?? {})[0]?.[0] ?? result.message, type: "danger" });

  function reload(keepOpen) {
    startTransition(async () => {
      const result = await tripsList({});
      if (result.status === "ok") setRows(result.data);
      if (keepOpen) {
        const one = await tripShow(keepOpen);
        if (one.status === "ok") setOpen(one.data);
      }
    });
  }

  function view(row) {
    startTransition(async () => {
      const result = await tripShow(row.trip_no);
      if (result.status === "ok") setOpen(result.data);
      else fail(result);
    });
  }

  function runStep() {
    startTransition(async () => {
      const result = await tripStep(step.trip.trip_no, step.kind, step.trip.by_day ? { at: step.at } : { km: step.km, photo_id: step.photo_id, at: step.at });
      if (result.status !== "ok") return fail(result);
      toast.add({ title: t(step.kind === "start" ? "trip.started" : "trip.completed", { no: step.trip.trip_no }), type: "success" });
      const no = step.trip.trip_no;
      setStep(null);
      reload(open?.trip_no === no ? no : null);
    });
  }

  function cancelTrip() {
    startTransition(async () => {
      const result = await tripStep(cancelling.trip_no, "cancel", { reason });
      if (result.status !== "ok") return fail(result);
      toast.add({ title: t("trip.cancelled", { no: cancelling.trip_no }), type: "success" });
      setCancelling(null);
      setReason("");
      setOpen(null);
      reload();
    });
  }

  function noShow(requestNo) {
    startTransition(async () => {
      const result = await tripNoShow(open.trip_no, requestNo);
      if (result.status !== "ok") return fail(result);
      reload(open.trip_no);
    });
  }

  /**
   * The admin's WhatsApp message, as Norban writes it today: the driver, his
   * phone and the vehicle, then who is picked up when and where, going where.
   */
  function copyMessage() {
    const lines = [`Driver ${open.driver}`, open.driver_phone ?? "", `Vehicle ${open.reg_no} (${open.vehicle})`, "For:"];
    open.requests
      .filter((r) => !["CANCELLED", "NO_SHOW"].includes(r.status))
      .forEach((r, i) => {
        const who = r.names.length ? r.names.join(", ") : (r.requested_by ?? r.request_no);
        lines.push(`${i + 1}. ${who} — ${hm(r.depart_at)}, ${r.pickup} → ${r.to}${r.contact_phone ? ` (${r.contact_phone})` : ""}`);
      });
    lines.push("Pls call him.");
    navigator.clipboard?.writeText(lines.filter(Boolean).join("\n")).then(
      () => toast.add({ title: t("trip.copied"), type: "success" }),
      () => toast.add({ title: lines.join(" "), type: "info" }),
    );
  }

  function addCost() {
    startTransition(async () => {
      const result = await tripExpense(open.trip_no, cost);
      if (result.status !== "ok") return fail(result);
      setCost({ kind: "TOLL", amount: "", note: "" });
      reload(open.trip_no);
    });
  }

  function removeCost(id) {
    startTransition(async () => {
      const result = await tripExpenseRemove(open.trip_no, id);
      if (result.status !== "ok") return fail(result);
      reload(open.trip_no);
    });
  }

  const shown = rows.map((r) => ({
    ...r,
    window: when(r.started_at ?? r.planned_start_at),
    driver_label: `${r.driver ?? ""}${r.driver_phone ? ` · ${r.driver_phone}` : ""}`,
    // Whether the driver accepted it in the app (user, 2026-12-03).
    accepted_label: r.status === "SCHEDULED" ? (r.accepted_at ? t("trip.accepted", { when: when(r.accepted_at) }) : t("trip.not_accepted")) : null,
  }));
  const info = (label, value) => (
    <div className="flex min-w-0 flex-col gap-0.5 border-b border-border pb-2">
      <dt className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{label}</dt>
      <dd className="text-sm break-words">{value === null || value === undefined || value === "" ? "—" : value}</dd>
    </div>
  );

  return (
    <div className="flex flex-col gap-4" aria-busy={pending || undefined}>
      <div className="grid gap-3 sm:grid-cols-4">
        {STATUSES.map((s) => (
          <div key={s} className="rounded-lg border border-border bg-surface px-4 py-3">
            <p className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{status[s]}</p>
            <p className="mt-1 text-xl font-semibold tabular-nums">{rows.filter((r) => r.status === s).length}</p>
          </div>
        ))}
      </div>
      <RecordsGrid
        exportName="transport-trips"
        rows={shown}
        header={{
          title: t("trip.title", { count: rows.length }),
          exportLabel: t("bill.excel"),
          searchLabel: t("bill.filters"),
          pick: { key: "status", label: t("f.status"), all: t("all"), options: STATUSES.map((s) => ({ value: s, label: status[s] })) },
        }}
        emptyText={t("trip.empty")}
        columns={[
          { key: "trip_no", label: t("trip.f.trip_no"), type: "mono" },
          { key: "window", label: t("trip.f.window") },
          { key: "destination", label: t("trip.f.destination") },
          { key: "reg_no", label: t("f.vehicle"), type: "mono" },
          { key: "driver_label", label: t("f.driver"), sub: "accepted_label" },
          { key: "passengers", label: t("req.f.passengers"), type: "number" },
          { key: "distance_km", label: t("trip.f.distance"), type: "number" },
          { key: "pay_total", label: t("trip.f.pay_total"), type: "number", format: money },
          { key: "status", label: t("f.status"), type: "badge", labels: status, tones: TRIP_TONES },
        ]}
        rowActions={[
          { key: "open", label: t("view"), icon: <Eye className="size-4" />, onClick: view },
          { key: "start", label: t("trip.start_btn"), icon: <Play className="size-4" />, onClick: (r) => setStep({ trip: r, kind: "start", km: "", photo_id: null, at: localNow() }), disabled: (r) => r.status !== "SCHEDULED" },
          { key: "end", label: t("trip.end_btn"), icon: <Flag className="size-4" />, onClick: (r) => setStep({ trip: r, kind: "complete", km: "", photo_id: null, at: localNow() }), disabled: (r) => r.status !== "STARTED" },
          // An ended trip corrected (2026-12-03): its times and km, with the reason; the driver's pay worked out again.
          ...(canEdit ? [{ key: "fix", label: t("fix.edit"), icon: <Pencil className="size-4" />, onClick: (r) => setFixing(r), disabled: (r) => r.status !== "COMPLETED" }] : []),
        ]}
      />

      {fixing ? (
        <TimesDialog
          entity="TRIP"
          row={fixing}
          withKm={!fixing.by_day}
          onClose={() => setFixing(null)}
          onDone={() => {
            setFixing(null);
            reload();
          }}
        />
      ) : null}

      {open ? (
        <Modal open onOpenChange={(next) => !next && setOpen(null)} title={`${t("trip.one")} — ${open.trip_no}`} className="max-h-[92vh] max-w-4xl overflow-y-auto">
          <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center gap-2">
              <Pill tone={TRIP_TONES[open.status]}>{status[open.status]}</Pill>
              {open.holiday ? <Pill tone="info">{t("trip.holiday")}</Pill> : null}
            </div>
            <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-3">
              {info(t("trip.f.destination"), open.destination)}
              {info(t("f.vehicle"), `${open.reg_no} — ${open.vehicle}`)}
              {info(t("f.driver"), `${open.driver}${open.driver_phone ? ` · ${open.driver_phone}` : ""} (${t(`opt.driver_type.${open.driver_type}`)})`)}
              {info(t("trip.start"), when(open.planned_start_at))}
              {info(t("trip.f.runs"), t(open.by_day ? "trip.runs_day" : "trip.runs_trip"))}
              {info(t("req.f.passengers"), open.passengers)}
              {info(t("trip.f.started_at"), open.started_at ? `${when(open.started_at)} · ${Number(open.start_km).toLocaleString("en-US")} km` : null)}
              {info(t("trip.f.ended_at"), open.ended_at ? `${when(open.ended_at)} · ${Number(open.end_km).toLocaleString("en-US")} km` : null)}
              {info(t("trip.f.distance"), open.distance_km !== null ? `${open.distance_km} km` : null)}
            </dl>
            {open.start_photo || open.end_photo ? (
              <div className="flex flex-wrap gap-4">
                {[
                  ["trip.f.start_photo", open.start_photo],
                  ["trip.f.end_photo", open.end_photo],
                ]
                  .filter(([, url]) => url)
                  .map(([label, url]) => (
                    <a key={label} href={url} target="_blank" rel="noreferrer" className="flex flex-col gap-1 text-xs text-foreground-muted">
                      {t(label)}
                      {/* eslint-disable-next-line @next/next/no-img-element */}
                      <img src={url} alt={t(label)} className="h-24 w-32 rounded border border-border object-cover" />
                    </a>
                  ))}
              </div>
            ) : null}

            {open.warnings?.length ? (
              <div className="rounded-md border border-warning bg-warning-subtle p-3 text-sm">
                <p className="mb-1 flex items-center gap-2 font-semibold text-warning">
                  <AlertTriangle className="size-4" /> {t("trip.warned")}
                </p>
                <ul className="list-disc pl-5">
                  {open.warnings.map((w) => (
                    <li key={w}>{w}</li>
                  ))}
                </ul>
              </div>
            ) : null}

            {open.status === "COMPLETED" ? (
              <section className="rounded-md border border-border p-3">
                <p className="mb-2 text-sm font-semibold">{t("trip.pay_title")}</p>
                {open.no_setting ? <p className="mb-2 text-sm text-warning">{t("trip.no_setting")}</p> : null}
                <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-5">
                  {info(t("trip.f.duty"), open.duty_hours !== null ? `${open.duty_hours} h` : null)}
                  {info(t("f.night_bill_amount"), money(open.night_bill))}
                  {info(t("f.holiday_duty_amount"), money(open.holiday_bill))}
                  {info(t("trip.f.ot"), `${open.ot_hours ?? 0} h · ${money(open.ot_amount)}`)}
                  {info(t("trip.f.pay_total"), <strong>{money(open.pay_total)}</strong>)}
                </dl>
              </section>
            ) : null}

            <section className="overflow-x-auto rounded-md border border-border">
              <div className="flex items-center justify-between border-b border-border bg-surface-muted px-3 py-1.5">
                <p className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{t("trip.pickups")}</p>
                <Button size="sm" variant="outline" onClick={copyMessage}>
                  <Copy /> {t("trip.copy_message")}
                </Button>
              </div>
              <table className="w-full text-sm">
                <thead className="text-left text-xs text-foreground-muted">
                  <tr className="border-b border-border">
                    <th className="px-3 py-1.5 font-semibold">{t("trip.f.time")}</th>
                    <th className="px-3 py-1.5 font-semibold">{t("trip.f.who")}</th>
                    <th className="px-3 py-1.5 font-semibold">{t("req.f.pickup")}</th>
                    <th className="px-3 py-1.5 font-semibold">{t("req.f.to_short")}</th>
                    <th className="px-3 py-1.5 font-semibold">{t("req.f.contact_phone")}</th>
                    <th className="px-3 py-1.5 font-semibold">{t("f.status")}</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  {open.requests.map((r) => (
                    <tr key={r.request_no} className="border-b border-border last:border-0">
                      <td className="px-3 py-2 whitespace-nowrap tabular-nums">{hm(r.depart_at)}</td>
                      <td className="px-3 py-2">
                        <span className="block">{r.names.length ? r.names.join(", ") : r.requested_by}</span>
                        <span className="block text-xs text-foreground-muted">
                          <span className="font-mono">{r.request_no}</span> · {t("trip.people", { n: r.passengers })} · {r.purpose}
                        </span>
                      </td>
                      <td className="px-3 py-2">{r.pickup}</td>
                      <td className="px-3 py-2">{r.to}</td>
                      <td className="px-3 py-2 whitespace-nowrap">
                        {r.contact_phone ? (
                          <a href={`tel:${r.contact_phone}`} className="inline-flex items-center gap-1 text-brand hover:underline">
                            <Phone className="size-3.5" /> {r.contact_phone}
                          </a>
                        ) : (
                          "—"
                        )}
                      </td>
                      <td className="px-3 py-2">{t(`req.status.${r.status}`)}</td>
                      <td className="px-3 py-2 text-right">
                        {open.status === "SCHEDULED" && r.status === "ASSIGNED" ? (
                          <Button size="sm" variant="outline" onClick={() => noShow(r.request_no)} disabled={pending}>
                            {t("trip.no_show")}
                          </Button>
                        ) : null}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </section>

            {["STARTED", "COMPLETED"].includes(open.status) ? (
              <section className="rounded-md border border-border">
                <p className="border-b border-border bg-surface-muted px-3 py-2 text-xs font-semibold tracking-wide text-foreground-muted uppercase">
                  {t("trip.costs")} · {money(open.expenses.reduce((n, e) => n + Number(e.amount), 0))}
                </p>
                {open.expenses.map((e) => (
                  <div key={e.id} className="flex items-center gap-3 border-b border-border px-3 py-2 text-sm last:border-0">
                    <span className="w-28">{t(`trip.cost.${e.kind}`)}</span>
                    <span className="w-28 text-right tabular-nums">{money(e.amount)}</span>
                    <span className="flex-1 text-foreground-muted">{e.note}</span>
                    {canEdit ? (
                      <button type="button" aria-label={t("trip.remove_cost")} onClick={() => removeCost(e.id)} className="text-foreground-muted hover:text-danger">
                        <Trash2 className="size-4" />
                      </button>
                    ) : null}
                  </div>
                ))}
                <div className="flex flex-wrap items-end gap-2 p-3">
                  <div className="w-36">
                    <Select value={cost.kind} onValueChange={(kind) => setCost((c) => ({ ...c, kind }))} options={EXPENSES.map((k) => ({ value: k, label: t(`trip.cost.${k}`) }))} aria-label={t("trip.cost_kind")} />
                  </div>
                  <Input className="w-32" type="number" step="0.01" placeholder={t("f.amount")} value={cost.amount} onChange={(e) => setCost((c) => ({ ...c, amount: e.target.value }))} aria-label={t("f.amount")} />
                  <Input className="min-w-40 flex-1" placeholder={t("trip.cost_note")} value={cost.note} onChange={(e) => setCost((c) => ({ ...c, note: e.target.value }))} aria-label={t("trip.cost_note")} />
                  <Button variant="outline" onClick={addCost} disabled={pending || !cost.amount}>
                    <Plus /> {t("trip.add_cost")}
                  </Button>
                </div>
              </section>
            ) : null}

            {open.cancel_reason ? <p className="text-sm text-foreground-muted">{t("trip.cancel_reason", { reason: open.cancel_reason })}</p> : null}

            <div className="flex flex-wrap justify-end gap-2">
              {/* Changing or cancelling a trip is the trip approver's (2026-12-03). */}
              {canApprove && open.status === "SCHEDULED" ? (
                <>
                  <Button variant="outline" onClick={() => setEditing(open)}>
                    {t("trip.edit")}
                  </Button>
                  <Button variant="danger" onClick={() => setCancelling(open)}>
                    {t("trip.cancel")}
                  </Button>
                </>
              ) : null}
              {open.status === "SCHEDULED" ? (
                <Button onClick={() => setStep({ trip: open, kind: "start", km: "", photo_id: null, at: localNow() })}>
                  <Play /> {t("trip.start_btn")}
                </Button>
              ) : null}
              {open.status === "STARTED" ? (
                <Button onClick={() => setStep({ trip: open, kind: "complete", km: "", photo_id: null, at: localNow() })}>
                  <Flag /> {t("trip.end_btn")}
                </Button>
              ) : null}
            </div>
          </div>
        </Modal>
      ) : null}

      {step ? (
        <Modal open onOpenChange={(next) => !next && setStep(null)} title={t(step.kind === "start" ? "trip.start_title" : "trip.end_title", { no: step.trip.trip_no })}>
          <div className="flex flex-col gap-3">
            <p className="text-sm text-foreground-muted">
              {step.trip.reg_no} · {step.trip.driver}
              {step.kind === "complete" && step.trip.start_km !== null ? ` · ${t("trip.started_at_km", { km: Number(step.trip.start_km).toLocaleString("en-US") })}` : ""}
            </p>
            {step.trip.by_day ? (
              <p className="rounded-md bg-surface-muted px-3 py-2 text-sm">{t("trip.by_day_step")}</p>
            ) : (
              <>
                <label className="flex flex-col gap-1.5 text-sm font-semibold">
                  {t(step.kind === "start" ? "trip.f.start_km" : "trip.f.end_km")} *
                  <Input type="number" value={step.km} onChange={(e) => setStep((s) => ({ ...s, km: e.target.value }))} autoFocus />
                </label>
                <PhotoInput label={t("photo.odometer")} value={step.photo_id} onChange={(id) => setStep((s) => ({ ...s, photo_id: id }))} />
              </>
            )}
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t(step.kind === "start" ? "trip.f.started_at" : "trip.f.ended_at")}
              <Input type="datetime-local" value={step.at} onChange={(e) => setStep((s) => ({ ...s, at: e.target.value }))} />
            </label>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setStep(null)}>
                {t("bill.close")}
              </Button>
              <Button onClick={runStep} disabled={pending || (!step.trip.by_day && (step.km === "" || !step.photo_id))}>
                {t(step.kind === "start" ? "trip.start_btn" : "trip.end_btn")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}

      {cancelling ? (
        <Modal open onOpenChange={(next) => !next && setCancelling(null)} title={t("trip.cancel_title", { no: cancelling.trip_no })}>
          <div className="flex flex-col gap-3">
            <p className="text-sm text-foreground-muted">{t("trip.cancel_hint")}</p>
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("req.f.reason")} *
              <Textarea rows={3} value={reason} onChange={(e) => setReason(e.target.value)} />
            </label>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setCancelling(null)}>
                {t("bill.close")}
              </Button>
              <Button variant="danger" onClick={cancelTrip} disabled={pending || !reason.trim()}>
                {t("trip.cancel")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}

      {editing ? (
        <AssignDialog
          trip={editing}
          options={options}
          onClose={() => setEditing(null)}
          onDone={() => {
            setEditing(null);
            reload(editing.trip_no);
          }}
        />
      ) : null}
    </div>
  );
}

export { TripsBoard };
