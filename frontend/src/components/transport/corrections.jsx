"use client";

import { useEffect, useState, useTransition } from "react";
import { History, Plus, Trash2 } from "lucide-react";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { DatePicker } from "@/components/ui/date-picker";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { clock12 } from "@/lib/clock";
import { billEdit, correctionHistory, dutyCorrect, tripCorrect } from "@/app/(app)/transport/[screen]/actions";

const MON = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
const day = (iso) => (iso ? `${iso.slice(8, 10)}-${MON[Number(iso.slice(5, 7)) - 1]}-${iso.slice(2, 4)}` : "—");
/** A logged value as read: "2026-12-03T16:30" → "03-Dec-26 04:30 PM", "2026-12-03" → "03-Dec-26". */
const shown = (v) => {
  if (v === null || v === undefined || v === "") return "—";
  if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(v)) return `${day(v)} ${clock12(v.slice(11, 16))}`;
  if (/^\d{4}-\d{2}-\d{2}$/.test(v)) return day(v);
  return v;
};
const fail = (toast, r) => toast.add({ title: Object.values(r.errors ?? {})[0]?.[0] ?? r.message, type: "danger" });

/**
 * A record's corrections (user, 2026-12-03): each with who, when, why and
 * every field's old → new value, newest first.
 */
function CorrectionLog({ entity, id }) {
  const t = useT("transport");
  const [rows, setRows] = useState(null);

  useEffect(() => {
    let live = true;
    correctionHistory(entity, id).then((r) => live && setRows(r.status === "ok" ? r.data : []));
    return () => {
      live = false;
    };
  }, [entity, id]);

  if (rows === null) return <p className="text-sm text-foreground-muted">{t("bill.loading")}</p>;
  if (rows.length === 0) return null;

  return (
    <section className="flex flex-col gap-2">
      <p className="flex items-center gap-1.5 text-xs font-semibold tracking-wide text-foreground-muted uppercase">
        <History className="size-3.5" />
        {t("fix.log_title")}
      </p>
      {rows.map((r, i) => (
        <div key={i} className="rounded-md border border-border px-3 py-2 text-sm">
          <p className="font-semibold">
            {t(`fix.action.${r.action}`)} — {r.reason}
          </p>
          <p className="text-xs text-foreground-muted">
            {r.by ?? "—"} · {shown(r.at)}
          </p>
          {Object.entries(r.changes ?? {}).map(([field, [from, to]]) => (
            <p key={field} className="mt-1 text-xs">
              <span className="font-medium">{t(`fix.field.${field}`)}:</span> <span className="text-foreground-muted line-through">{field === "lines" ? (JSON.parse(from ?? "[]") || []).join("; ") : shown(from)}</span> → {field === "lines" ? (JSON.parse(to ?? "[]") || []).join("; ") : shown(to)}
            </p>
          ))}
        </div>
      ))}
    </section>
  );
}

/** One reason, then the step (cancel a bill or job, take a posting, approval or payment back). */
function ReasonDialog({ title, description, confirmLabel, danger = true, run, onClose, onDone }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [reason, setReason] = useState("");
  const [busy, startTransition] = useTransition();

  function go() {
    startTransition(async () => {
      const r = await run(reason);
      if (r.status !== "ok") return fail(toast, r);
      onDone(r);
    });
  }

  return (
    <Modal open onOpenChange={(next) => !next && onClose()} title={title} description={description}>
      <div className="flex flex-col gap-3">
        <label className="flex flex-col gap-1.5 text-sm font-semibold">
          {t("fix.reason")} *
          <Textarea rows={3} value={reason} onChange={(e) => setReason(e.target.value)} />
        </label>
        <div className="flex justify-end gap-2">
          <Button variant="outline" onClick={onClose}>
            {t("bill.close")}
          </Button>
          <Button variant={danger ? "danger" : "primary"} onClick={go} disabled={busy || !reason.trim()}>
            {confirmLabel}
          </Button>
        </div>
      </div>
    </Modal>
  );
}

/**
 * An ended trip or day corrected (`entity`: "TRIP" | "DUTY"): its start and
 * end times and — an office vehicle's trip, or a rental vehicle's day — its
 * start and end km; the driver's pay is worked out again. Its log under it.
 */
function TimesDialog({ entity, row, withKm, onClose, onDone }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [form, setForm] = useState({ started_at: row.started_at ?? "", ended_at: row.ended_at ?? "", start_km: row.start_km ?? "", end_km: row.end_km ?? "", reason: "" });
  const [busy, startTransition] = useTransition();
  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }));

  function save() {
    startTransition(async () => {
      const payload = { reason: form.reason, started_at: form.started_at, ended_at: form.ended_at, ...(withKm ? { start_km: form.start_km, end_km: form.end_km } : {}) };
      const r = entity === "TRIP" ? await tripCorrect(row.trip_no, payload) : await dutyCorrect(row.id, payload);
      if (r.status !== "ok") return fail(toast, r);
      toast.add({ title: r.data.regenerate ? t("fix.saved_regenerate") : t("fix.saved"), type: "success" });
      onDone(r);
    });
  }

  return (
    <Modal open onOpenChange={(next) => !next && onClose()} title={t(entity === "TRIP" ? "fix.trip_title" : "fix.duty_title", { no: row.trip_no ?? row.reg_no ?? "" })} description={t("fix.times_hint")} className="max-h-[92vh] max-w-2xl overflow-y-auto">
      <div className="flex flex-col gap-4">
        <div className="grid gap-4 sm:grid-cols-2">
          <label className="flex flex-col gap-1.5 text-sm font-semibold">
            {t("fix.field.started_at")} *
            <Input type="datetime-local" value={form.started_at} onChange={set("started_at")} />
          </label>
          <label className="flex flex-col gap-1.5 text-sm font-semibold">
            {t("fix.field.ended_at")} *
            <Input type="datetime-local" value={form.ended_at} onChange={set("ended_at")} />
          </label>
          {withKm ? (
            <>
              <label className="flex flex-col gap-1.5 text-sm font-semibold">
                {t("fix.field.start_km")} *
                <Input type="number" min="0" value={form.start_km} onChange={set("start_km")} />
              </label>
              <label className="flex flex-col gap-1.5 text-sm font-semibold">
                {t("fix.field.end_km")} *
                <Input type="number" min="0" value={form.end_km} onChange={set("end_km")} />
              </label>
            </>
          ) : null}
        </div>
        <label className="flex flex-col gap-1.5 text-sm font-semibold">
          {t("fix.reason")} *
          <Textarea rows={2} value={form.reason} onChange={set("reason")} />
        </label>
        <div className="flex justify-end gap-2">
          <Button variant="outline" onClick={onClose}>
            {t("bill.close")}
          </Button>
          <Button onClick={save} disabled={busy || !form.reason.trim()}>
            {t("fix.save")}
          </Button>
        </div>
        <CorrectionLog entity={entity} id={row.id} />
      </div>
    </Modal>
  );
}

/** A maintenance bill corrected while it is not posted: its number, date, workshop, who paid, and its lines. */
function BillEditDialog({ bill, workshops, onClose, onDone }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [form, setForm] = useState({ bill_no: bill.bill_no ?? "", bill_date: bill.bill_date ?? "", workshop_id: "", reason: "" });
  const [lines, setLines] = useState(() => bill.lines.map((l) => ({ item_name: l.item, quantity: l.qty ?? "", unit: l.unit ?? "", amount: l.amount })));
  const [busy, startTransition] = useTransition();
  const total = lines.reduce((n, l) => n + Number(l.amount || 0), 0);
  const setLine = (i, k, v) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, [k]: v } : l)));

  function save() {
    startTransition(async () => {
      const r = await billEdit(bill.id, {
        reason: form.reason,
        bill_no: form.bill_no,
        bill_date: form.bill_date,
        ...(form.workshop_id ? { workshop_id: form.workshop_id } : {}),
        lines: lines.filter((l) => l.item_name.trim()).map((l) => ({ item_name: l.item_name, quantity: l.quantity === "" ? null : l.quantity, unit: l.unit || null, amount: l.amount || 0 })),
      });
      if (r.status !== "ok") return fail(toast, r);
      toast.add({ title: t("fix.saved"), type: "success" });
      onDone(r);
    });
  }

  return (
    <Modal open onOpenChange={(next) => !next && onClose()} title={t("fix.bill_title", { no: bill.bill_no })} description={t("fix.bill_hint")} className="max-h-[92vh] max-w-4xl overflow-y-auto">
      <div className="flex flex-col gap-4">
        <div className="grid gap-4 sm:grid-cols-3">
          <label className="flex flex-col gap-1.5 text-sm font-semibold">
            {t("bill.col.bill_no")} *
            <Input value={form.bill_no} onChange={(e) => setForm((f) => ({ ...f, bill_no: e.target.value }))} />
          </label>
          <label className="flex flex-col gap-1.5 text-sm font-semibold">
            {t("bill.col.date")} *
            <DatePicker value={form.bill_date || null} onChange={(v) => setForm((f) => ({ ...f, bill_date: v ?? "" }))} aria-label={t("bill.col.date")} />
          </label>
          <label className="flex flex-col gap-1.5 text-sm font-semibold">
            {t("bill.col.workshop")}
            <Select
              value={form.workshop_id}
              onValueChange={(v) => setForm((f) => ({ ...f, workshop_id: v ?? "" }))}
              options={[{ value: "", label: bill.workshop || "—" }, ...workshops.map((w) => ({ value: w.id, label: w.name }))]}
              aria-label={t("bill.col.workshop")}
            />
          </label>
        </div>
        <div className="overflow-x-auto rounded-md border border-border">
          <table className="w-full min-w-[640px] text-sm">
            <thead className="bg-brand text-left text-xs text-brand-foreground uppercase">
              <tr>
                <th className="px-2 py-2">{t("bill.col.type")}</th>
                <th className="w-24 px-2 py-2 text-right">{t("bill.col.qty")}</th>
                <th className="w-24 px-2 py-2">{t("bill.col.unit")}</th>
                <th className="w-32 px-2 py-2 text-right">{t("bill.col.amount")}</th>
                <th className="w-10 px-2 py-2" />
              </tr>
            </thead>
            <tbody>
              {lines.map((l, i) => (
                <tr key={i} className="border-t border-border">
                  <td className="px-2 py-1.5">
                    <Input value={l.item_name} onChange={(e) => setLine(i, "item_name", e.target.value)} aria-label={`${t("bill.col.type")} ${i + 1}`} />
                  </td>
                  <td className="px-2 py-1.5">
                    <Input type="number" min="0" step="0.001" className="text-right" value={l.quantity} onChange={(e) => setLine(i, "quantity", e.target.value)} aria-label={`${t("bill.col.qty")} ${i + 1}`} />
                  </td>
                  <td className="px-2 py-1.5">
                    <Input value={l.unit} onChange={(e) => setLine(i, "unit", e.target.value)} aria-label={`${t("bill.col.unit")} ${i + 1}`} />
                  </td>
                  <td className="px-2 py-1.5">
                    <Input type="number" min="0" step="0.01" className="text-right" value={l.amount} onChange={(e) => setLine(i, "amount", e.target.value)} aria-label={`${t("bill.col.amount")} ${i + 1}`} />
                  </td>
                  <td className="px-2 py-1.5 text-center">
                    <Button variant="ghost" size="sm" onClick={() => setLines((ls) => ls.filter((_, j) => j !== i))} disabled={lines.length === 1} aria-label={t("fix.remove_line")}>
                      <Trash2 className="size-4" />
                    </Button>
                  </td>
                </tr>
              ))}
              <tr className="border-t border-border bg-surface-muted font-semibold">
                <td colSpan={3} className="px-2 py-2">
                  <Button variant="outline" size="sm" onClick={() => setLines((ls) => [...ls, { item_name: "", quantity: "", unit: "", amount: "" }])}>
                    <Plus className="size-4" />
                    {t("fix.add_line")}
                  </Button>
                </td>
                <td className="px-2 py-2 text-right tabular-nums">{total.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td>
                <td />
              </tr>
            </tbody>
          </table>
        </div>
        <label className="flex flex-col gap-1.5 text-sm font-semibold">
          {t("fix.reason")} *
          <Textarea rows={2} value={form.reason} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} />
        </label>
        <div className="flex justify-end gap-2">
          <Button variant="outline" onClick={onClose}>
            {t("bill.close")}
          </Button>
          <Button onClick={save} disabled={busy || !form.reason.trim() || !form.bill_no.trim() || !form.bill_date}>
            {t("fix.save")}
          </Button>
        </div>
      </div>
    </Modal>
  );
}

export { CorrectionLog, ReasonDialog, TimesDialog, BillEditDialog };
