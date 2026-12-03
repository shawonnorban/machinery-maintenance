"use client";

import { useState, useTransition } from "react";
import { Ban, Eye, Pencil, Plus, Trash2, Wrench, CheckCheck } from "lucide-react";
import { RecordsGrid } from "@/components/erp/records-grid";
import { UomSelect } from "@/components/erp/uom-select";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { jobCancel, jobEdit, maintenanceClose, maintenanceList, maintenanceOpen, maintenanceShow } from "@/app/(app)/transport/[screen]/actions";
import { CorrectionLog, ReasonDialog } from "./corrections";
import { localNow, money, when } from "./shared";

const KINDS = ["PREVENTIVE", "BREAKDOWN", "OTHER"];
const blankLine = () => ({ item_name: "", quantity: "", unit: "", amount: "" });

/**
 * Transport → Maintenance (AnnotechERP 39, step 3; plan §10.4). Open jobs
 * first: opening one takes the vehicle out of service at once — no trip can
 * be given it — and closing it with the workshop's bill (its lines, the units
 * from the master) brings the vehicle back and moves a service plan's "last
 * done" on. Closed jobs join the Maintenance Bills.
 *
 * @param {{ initial: object[], vehicles: object[], plans: object[], workshops: object[] }} props
 */
function MaintenanceJobs({ initial, vehicles, plans, workshops, canEdit = false }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [rows, setRows] = useState(initial);
  const [opening, setOpening] = useState(null);
  const [closing, setClosing] = useState(null);
  const [viewing, setViewing] = useState(null);
  const [fixing, setFixing] = useState(null); // {job, kind: "edit"|"cancel", form}
  const [busy, startTransition] = useTransition();
  const kinds = Object.fromEntries(KINDS.map((k) => [k, t(`mt.kind.${k}`)]));
  const fail = (result) => toast.add({ title: Object.values(result.errors ?? {})[0]?.[0] ?? result.message, type: "danger" });

  function reload() {
    startTransition(async () => {
      const result = await maintenanceList();
      if (result.status === "ok") setRows(result.data);
    });
  }

  function open() {
    startTransition(async () => {
      const result = await maintenanceOpen(opening);
      if (result.status !== "ok") return fail(result);
      toast.add({ title: t("mt.opened", { no: result.data.job_no }), type: "success" });
      setOpening(null);
      reload();
    });
  }

  function close() {
    startTransition(async () => {
      const lines = closing.lines.filter((l) => l.item_name.trim() && l.amount !== "");
      const result = await maintenanceClose(closing.job.job_no, { ...closing.form, lines });
      if (result.status !== "ok") return fail(result);
      toast.add({ title: t("mt.closed", { no: closing.job.job_no }), type: "success" });
      setClosing(null);
      reload();
    });
  }

  function view(row) {
    startTransition(async () => {
      const result = await maintenanceShow(row.job_no);
      if (result.status === "ok") setViewing(result.data);
    });
  }

  const setLine = (i, key, value) => setClosing((c) => ({ ...c, lines: c.lines.map((l, j) => (j === i ? { ...l, [key]: value } : l)) }));
  const vehiclePlans = opening ? plans.filter((p) => p.vehicle_id === opening.vehicle_id && p.active) : [];
  const total = closing ? closing.lines.reduce((n, l) => n + Number(l.amount || 0), 0) : 0;

  return (
    <div className="flex flex-col gap-4" aria-busy={busy || undefined}>
      <div className="grid gap-3 sm:grid-cols-3">
        {[
          [t("mt.open_jobs"), rows.filter((r) => r.status === "OPEN").length],
          [t("mt.closed_jobs"), rows.filter((r) => r.status === "CLOSED").length],
          [t("mt.cost"), money(rows.reduce((n, r) => n + Number(r.total_amount ?? 0), 0))],
        ].map(([label, value]) => (
          <div key={label} className="rounded-lg border border-border bg-surface px-4 py-3">
            <p className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{label}</p>
            <p className="mt-1 text-xl font-semibold tabular-nums">{value}</p>
          </div>
        ))}
      </div>
      <RecordsGrid
        exportName="transport-maintenance"
        rows={rows.map((r) => ({ ...r, opened_label: when(r.opened_at), closed_label: when(r.closed_at) }))}
        header={{
          title: t("mt.title", { count: rows.length }),
          exportLabel: t("bill.excel"),
          searchLabel: t("bill.filters"),
          pick: { key: "status", label: t("f.status"), all: t("all"), options: ["OPEN", "CLOSED", "VOID"].map((s) => ({ value: s, label: t(`mt.status.${s}`) })) },
          action: (
            <Button onClick={() => setOpening({ vehicle_id: "", kind: "BREAKDOWN", service_plan_id: "", problem: "", odometer_km: "", opened_at: localNow() })}>
              <Plus /> {t("mt.new")}
            </Button>
          ),
        }}
        emptyText={t("mt.empty")}
        columns={[
          { key: "job_no", label: t("mt.f.job_no"), type: "mono" },
          { key: "reg_no", label: t("f.reg_no"), type: "mono" },
          { key: "kind", label: t("mt.f.kind"), type: "badge", labels: kinds },
          { key: "problem", label: t("mt.f.problem") },
          { key: "opened_label", label: t("mt.f.opened_at") },
          { key: "days_out", label: t("mt.f.days_out"), type: "number" },
          { key: "workshop_name", label: t("f.workshop") },
          { key: "total_amount", label: t("f.amount"), type: "number", format: money },
          { key: "status", label: t("f.status"), type: "badge", labels: { OPEN: t("mt.status.OPEN"), CLOSED: t("mt.status.CLOSED"), VOID: t("mt.status.VOID") }, tones: { OPEN: "warning", CLOSED: "success", VOID: "neutral" } },
        ]}
        rowActions={[
          { key: "view", label: t("view"), icon: <Eye className="size-4" />, onClick: view },
          {
            key: "close",
            label: t("mt.close"),
            icon: <CheckCheck className="size-4" />,
            onClick: (r) =>
              setClosing({ job: r, form: { bill_no: "", bill_date: localNow().slice(0, 10), workshop_id: "", paid_by: "COMPANY", odometer_km: r.odometer_km ?? "", closed_at: localNow() }, lines: [blankLine(), blankLine()] }),
            disabled: (r) => r.status !== "OPEN",
          },
          // A wrong open job corrected or cancelled, with the reason (2026-12-03); a closed one is corrected on Maintenance Bills.
          ...(canEdit
            ? [
                { key: "fix", label: t("fix.edit"), icon: <Pencil className="size-4" />, onClick: (r) => setFixing({ job: r, kind: "edit", form: { kind: r.kind, problem: r.problem ?? "", odometer_km: r.odometer_km ?? "", reason: "" } }), disabled: (r) => r.status !== "OPEN" },
                { key: "cancel", label: t("fix.cancel"), icon: <Ban className="size-4" />, onClick: (r) => setFixing({ job: r, kind: "cancel" }), disabled: (r) => r.status !== "OPEN" },
              ]
            : []),
        ]}
      />

      {fixing?.kind === "edit" ? (
        <Modal open onOpenChange={(next) => !next && setFixing(null)} title={t("fix.job_title", { no: fixing.job.job_no })} className="max-w-xl">
          <div className="flex flex-col gap-3">
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("mt.f.kind")} *
              <Select value={fixing.form.kind} onValueChange={(v) => setFixing((f) => ({ ...f, form: { ...f.form, kind: v } }))} options={KINDS.map((k) => ({ value: k, label: kinds[k] }))} aria-label={t("mt.f.kind")} />
            </label>
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("mt.f.problem")} *
              <Textarea rows={3} value={fixing.form.problem} onChange={(e) => setFixing((f) => ({ ...f, form: { ...f.form, problem: e.target.value } }))} />
            </label>
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("mt.f.odometer")}
              <Input type="number" min="0" value={fixing.form.odometer_km} onChange={(e) => setFixing((f) => ({ ...f, form: { ...f.form, odometer_km: e.target.value } }))} />
            </label>
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("fix.reason")} *
              <Textarea rows={2} value={fixing.form.reason} onChange={(e) => setFixing((f) => ({ ...f, form: { ...f.form, reason: e.target.value } }))} />
            </label>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setFixing(null)}>
                {t("bill.close")}
              </Button>
              <Button
                disabled={busy || !fixing.form.reason.trim() || !fixing.form.problem.trim()}
                onClick={() =>
                  startTransition(async () => {
                    const f = fixing.form;
                    const result = await jobEdit(fixing.job.job_no, { reason: f.reason, kind: f.kind, problem: f.problem, odometer_km: f.odometer_km === "" ? null : f.odometer_km });
                    if (result.status !== "ok") return fail(result);
                    toast.add({ title: t("fix.saved"), type: "success" });
                    setFixing(null);
                    reload();
                  })
                }
              >
                {t("fix.save")}
              </Button>
            </div>
            <CorrectionLog entity="JOB" id={fixing.job.id} />
          </div>
        </Modal>
      ) : null}
      {fixing?.kind === "cancel" ? (
        <ReasonDialog
          title={t("fix.cancel_job_title", { no: fixing.job.job_no })}
          description={t("fix.cancel_job_hint")}
          confirmLabel={t("fix.cancel_job")}
          run={(reason) => jobCancel(fixing.job.job_no, reason)}
          onClose={() => setFixing(null)}
          onDone={() => {
            toast.add({ title: t("fix.job_cancelled", { no: fixing.job.job_no }), type: "success" });
            setFixing(null);
            reload();
          }}
        />
      ) : null}

      {opening ? (
        <Modal open onOpenChange={(next) => !next && setOpening(null)} title={t("mt.new")}>
          <div className="flex flex-col gap-3">
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("f.vehicle")} *
              <Select value={opening.vehicle_id} onValueChange={(v) => setOpening((o) => ({ ...o, vehicle_id: v, service_plan_id: "" }))} options={vehicles.map((v) => ({ value: v.id, label: `${v.reg_no} — ${v.name}` }))} placeholder={t("trip.pick_vehicle")} />
            </label>
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("mt.f.kind")} *
              <Select value={opening.kind} onValueChange={(v) => setOpening((o) => ({ ...o, kind: v }))} options={KINDS.map((k) => ({ value: k, label: kinds[k] }))} />
            </label>
            {opening.kind === "PREVENTIVE" && vehiclePlans.length ? (
              <label className="flex flex-col gap-1.5 text-sm font-semibold">
                {t("mt.f.service_plan")}
                <Select value={opening.service_plan_id} onValueChange={(v) => setOpening((o) => ({ ...o, service_plan_id: v }))} options={vehiclePlans.map((p) => ({ value: p.id, label: p.name }))} />
              </label>
            ) : null}
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("mt.f.problem")} *
              <Textarea rows={3} value={opening.problem} onChange={(e) => setOpening((o) => ({ ...o, problem: e.target.value }))} />
            </label>
            <div className="grid gap-3 sm:grid-cols-2">
              <label className="flex flex-col gap-1.5 text-sm font-semibold">
                {t("f.odometer_km")}
                <Input type="number" value={opening.odometer_km} onChange={(e) => setOpening((o) => ({ ...o, odometer_km: e.target.value }))} />
              </label>
              <label className="flex flex-col gap-1.5 text-sm font-semibold">
                {t("mt.f.opened_at")}
                <Input type="datetime-local" value={opening.opened_at} onChange={(e) => setOpening((o) => ({ ...o, opened_at: e.target.value }))} />
              </label>
            </div>
            <p className="rounded-md bg-warning-subtle px-3 py-2 text-sm text-warning">{t("mt.out_of_service")}</p>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setOpening(null)}>
                {t("bill.close")}
              </Button>
              <Button onClick={open} disabled={busy || !opening.vehicle_id || !opening.problem.trim()}>
                <Wrench /> {t("mt.open_btn")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}

      {closing ? (
        <Modal open onOpenChange={(next) => !next && setClosing(null)} title={t("mt.close_title", { no: closing.job.job_no, vehicle: closing.job.reg_no })} className="max-w-3xl">
          <div className="flex flex-col gap-3">
            <div className="grid gap-3 sm:grid-cols-3">
              {[
                ["bill_no", t("f.bill_no"), "text"],
                ["bill_date", t("f.bill_date"), "date"],
                ["odometer_km", t("f.odometer_km"), "number"],
                ["closed_at", t("mt.f.closed_at"), "datetime-local"],
              ].map(([key, label, type]) => (
                <label key={key} className="flex flex-col gap-1.5 text-sm font-semibold">
                  {label}
                  {["bill_no", "bill_date"].includes(key) ? " *" : ""}
                  <Input type={type} value={closing.form[key] ?? ""} onChange={(e) => setClosing((c) => ({ ...c, form: { ...c.form, [key]: e.target.value } }))} />
                </label>
              ))}
              <label className="flex flex-col gap-1.5 text-sm font-semibold">
                {t("f.workshop")} *
                <Select
                  value={closing.form.workshop_id}
                  onValueChange={(v) => setClosing((c) => ({ ...c, form: { ...c.form, workshop_id: v } }))}
                  options={workshops.map((w) => ({ value: w.id, label: w.name }))}
                  placeholder={t("ws.pick")}
                  aria-label={t("f.workshop")}
                />
              </label>
              <label className="flex flex-col gap-1.5 text-sm font-semibold">
                {t("f.paid_by")}
                <Select value={closing.form.paid_by} onValueChange={(v) => setClosing((c) => ({ ...c, form: { ...c.form, paid_by: v } }))} options={["COMPANY", "DRIVER", "VENDOR"].map((p) => ({ value: p, label: t(`opt.paid_by.${p}`) }))} />
              </label>
            </div>
            <div className="overflow-x-auto rounded-md border border-border">
              <table className="w-full text-sm">
                <thead className="bg-surface-muted text-left text-xs font-semibold text-foreground-muted uppercase">
                  <tr>
                    <th className="px-2 py-2">{t("f.item")}</th>
                    <th className="w-24 px-2 py-2">{t("f.quantity")}</th>
                    <th className="w-36 px-2 py-2">{t("f.unit")}</th>
                    <th className="w-32 px-2 py-2 text-right">{t("f.amount")}</th>
                    <th className="w-10" />
                  </tr>
                </thead>
                <tbody>
                  {closing.lines.map((l, i) => (
                    <tr key={i} className="border-t border-border">
                      <td className="px-2 py-1.5">
                        <Input value={l.item_name} onChange={(e) => setLine(i, "item_name", e.target.value)} aria-label={t("f.item")} />
                      </td>
                      <td className="px-2 py-1.5">
                        <Input type="number" value={l.quantity} onChange={(e) => setLine(i, "quantity", e.target.value)} aria-label={t("f.quantity")} />
                      </td>
                      <td className="px-2 py-1.5">
                        <UomSelect value={l.unit} onChange={(v) => setLine(i, "unit", v)} compact aria-label={t("f.unit")} />
                      </td>
                      <td className="px-2 py-1.5">
                        <Input type="number" step="0.01" className="text-right" value={l.amount} onChange={(e) => setLine(i, "amount", e.target.value)} aria-label={t("f.amount")} />
                      </td>
                      <td className="px-2 py-1.5 text-center">
                        <button type="button" onClick={() => setClosing((c) => ({ ...c, lines: c.lines.filter((_, j) => j !== i) }))} className="text-foreground-muted hover:text-danger" aria-label={t("mt.remove_line")}>
                          <Trash2 className="size-4" />
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="flex items-center justify-between">
              <Button variant="outline" size="sm" onClick={() => setClosing((c) => ({ ...c, lines: [...c.lines, blankLine()] }))}>
                <Plus /> {t("mt.add_line")}
              </Button>
              <p className="text-sm font-semibold tabular-nums">
                {t("bill.total")}: {money(total)}
              </p>
            </div>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setClosing(null)}>
                {t("bill.close")}
              </Button>
              <Button onClick={close} disabled={busy || !closing.form.bill_no || !closing.form.workshop_id || total <= 0}>
                <CheckCheck /> {t("mt.close")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}

      {viewing ? (
        <Modal open onOpenChange={(next) => !next && setViewing(null)} title={`${viewing.job_no} — ${viewing.reg_no}`} className="max-w-3xl">
          <div className="flex flex-col gap-3 text-sm">
            <p>
              <strong>{kinds[viewing.kind]}</strong> · {viewing.problem}
              {viewing.service_plan ? ` · ${viewing.service_plan}` : ""}
            </p>
            <p className="text-foreground-muted">
              {when(viewing.opened_at)} → {viewing.closed_at ? when(viewing.closed_at) : t("mt.status.OPEN")} · {viewing.workshop_name ?? ""} {viewing.bill_no ? `· ${viewing.bill_no}` : ""}
            </p>
            {viewing.lines.length ? (
              <table className="w-full rounded-md border border-border">
                <tbody>
                  {viewing.lines.map((l) => (
                    <tr key={l.line_no} className="border-t border-border">
                      <td className="px-3 py-1.5">{l.item_name}</td>
                      <td className="px-3 py-1.5 text-right tabular-nums">{l.quantity === null ? "" : Number(l.quantity)}</td>
                      <td className="px-3 py-1.5">{l.unit ?? ""}</td>
                      <td className="px-3 py-1.5 text-right tabular-nums">{money(l.amount)}</td>
                    </tr>
                  ))}
                  <tr className="border-t border-border bg-surface-muted font-semibold">
                    <td className="px-3 py-1.5" colSpan={3}>
                      {t("bill.total")}
                    </td>
                    <td className="px-3 py-1.5 text-right tabular-nums">{money(viewing.total_amount)}</td>
                  </tr>
                </tbody>
              </table>
            ) : null}
          </div>
        </Modal>
      ) : null}
    </div>
  );
}

export { MaintenanceJobs };
