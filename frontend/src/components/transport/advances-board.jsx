"use client";

import { useState, useTransition } from "react";
import { CheckCheck, Eye, HandCoins, Plus, Save, Trash2, Undo2 } from "lucide-react";
import { cn } from "@/lib/utils";
import { RecordsGrid } from "@/components/erp/records-grid";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { DatePicker } from "@/components/ui/date-picker";
import { Select } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { advanceGive, advanceLine, advanceLineRemove, advanceReopen, advanceSave, advanceSettle, advanceShow, advances } from "@/app/(app)/transport/[screen]/actions";
import { ReasonDialog } from "./corrections";
import { PhotoInput } from "./photo-input";
import { money, when } from "./shared";

const METHODS = ["CASH", "BKASH", "NAGAD", "BANK"];
const LINE_KINDS = ["FOOD", "REPAIR", "WASH", "OTHER"];
const today = () => new Date().toISOString().slice(0, 10);

/** "+ 1,000.00 to return" / "− 500.00 to pay him" / "0.00". */
function Balance({ value, t }) {
  const n = Number(value ?? 0);
  if (n === 0) return <span className="tabular-nums">{money(0)}</span>;
  return n > 0 ? (
    <span className="font-semibold text-success tabular-nums">{t("adv.to_return", { amount: money(n) })}</span>
  ) : (
    <span className="font-semibold text-danger tabular-nums">{t("adv.to_pay", { amount: money(-n) })}</span>
  );
}

/** One ticked list — the fuel fills or the trip expenses he may have paid from the advance. */
function TickList({ title, items, picked, onToggle, render, disabled }) {
  return (
    <section className="rounded-md border border-border">
      <p className="border-b border-border bg-surface-muted px-3 py-2 text-sm font-semibold">{title}</p>
      {items.length === 0 ? <p className="px-3 py-3 text-xs text-foreground-muted">—</p> : null}
      <ul className="max-h-56 divide-y divide-border overflow-y-auto">
        {items.map((item) => (
          <li key={item.id}>
            <label className={cn("flex items-center gap-3 px-3 py-2 text-sm", !disabled && "cursor-pointer hover:bg-surface-muted")}>
              <input type="checkbox" className="size-4 accent-brand" checked={picked.includes(item.id)} onChange={() => onToggle(item.id)} disabled={disabled} />
              <span className="min-w-0 flex-1">{render(item)}</span>
              <span className="shrink-0 font-semibold tabular-nums">{money(item.amount)}</span>
            </label>
          </li>
        ))}
      </ul>
    </section>
  );
}

/**
 * Transport → Costs → Cash Advances (AnnotechERP 39, plan §9 #5). Cash given
 * to a driver for the road is accounted for before it is closed: the fuel
 * fills and trip expenses he paid from it are ticked (they stay on their own
 * records, so nothing counts twice), other spending is written as lines with
 * a receipt, and settling fixes what is left to give back or to pay him.
 * A second advance while one is open asks to be confirmed.
 *
 * @param {{ initial: object[], drivers: object[], vehicles: object[], canManage: boolean, canApprove: boolean }} props
 */
function AdvancesBoard({ initial, drivers, vehicles, canManage, canApprove }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [rows, setRows] = useState(initial);
  const [giving, setGiving] = useState(null);
  const [open, setOpen] = useState(null); // the advance shown, with its ticks and the line being written
  const [reopening, setReopening] = useState(null);
  const [busy, startTransition] = useTransition();
  const fail = (r) => toast.add({ title: Object.values(r.errors ?? {})[0]?.[0] ?? r.message, type: "danger" });
  const statuses = { OPEN: t("adv.status.OPEN"), SETTLED: t("adv.status.SETTLED") };
  const kinds = Object.fromEntries(LINE_KINDS.map((k) => [k, t(`adv.kind.${k}`)]));
  const expenseKinds = (k) => t(`trip.cost.${k}`);

  const reload = async () => {
    const list = await advances();
    if (list.status === "ok") setRows(list.data);
  };
  const show = (data) =>
    setOpen({
      data,
      fuel: data.fuel.map((f) => f.id),
      expenses: data.expenses.map((e) => e.id),
      line: { spent_on: today(), kind: "FOOD", amount: "", note: "", receipt_photo_id: null },
      settle: { settled_on: today(), note: "" },
    });
  const view = (row) =>
    startTransition(async () => {
      const r = await advanceShow(row.advance_no);
      if (r.status !== "ok") return fail(r);
      show(r.data);
    });
  const step = (fn, message) =>
    startTransition(async () => {
      const r = await fn();
      if (r.status !== "ok") return fail(r);
      if (message) toast.add({ title: message, type: "success" });
      show(r.data);
      await reload();
    });

  function give(confirm) {
    startTransition(async () => {
      const { warning, ...payload } = giving;
      const r = await advanceGive({ ...payload, confirm: confirm || undefined });
      if (r.status !== "ok") {
        // A driver with an advance still open: say which, and let it be given anyway.
        if (r.errors?.confirm) return setGiving((g) => ({ ...g, warning: r.errors.confirm[0] }));
        return fail(r);
      }
      toast.add({ title: t("adv.given", { no: r.data.advance_no }), type: "success" });
      setGiving(null);
      await reload();
    });
  }

  const d = open?.data;
  const toggle = (key) => (id) => setOpen((o) => ({ ...o, [key]: o[key].includes(id) ? o[key].filter((x) => x !== id) : [...o[key], id] }));
  const allFuel = d ? [...d.fuel, ...(d.candidates?.fuel ?? [])] : [];
  const allExpenses = d ? [...d.expenses, ...(d.candidates?.expenses ?? [])] : [];
  const tickedTotal = d
    ? allFuel.filter((f) => open.fuel.includes(f.id)).reduce((n, f) => n + Number(f.amount), 0) +
      allExpenses.filter((e) => open.expenses.includes(e.id)).reduce((n, e) => n + Number(e.amount), 0) +
      d.lines.reduce((n, l) => n + Number(l.amount), 0)
    : 0;
  const dirty = d && (open.fuel.join() !== d.fuel.map((f) => f.id).join() || open.expenses.join() !== d.expenses.map((e) => e.id).join());
  const editable = d?.status === "OPEN" && canManage;

  return (
    <>
      <RecordsGrid
        exportName="transport-advances"
        rows={rows.map((r) => ({ ...r, driver_label: `${r.driver ?? ""}${r.driver_type ? ` (${t(`opt.driver_type.${r.driver_type}`)})` : ""}`, balance_label: Number(r.balance) }))}
        header={{
          title: t("adv.title", { count: rows.length }),
          exportLabel: t("bill.excel"),
          searchLabel: t("bill.filters"),
          pick: { key: "status", label: t("f.status"), all: t("all"), options: Object.entries(statuses).map(([value, label]) => ({ value, label })) },
          action: canManage ? (
            <Button variant="primary" onClick={() => setGiving({ driver_id: "", vehicle_id: "", given_on: today(), amount: "", payment_method: "CASH", payment_ref: "", purpose: "", warning: null })}>
              <Plus /> {t("adv.new")}
            </Button>
          ) : null,
        }}
        emptyText={t("adv.empty")}
        columns={[
          { key: "advance_no", label: t("adv.f.no"), type: "mono" },
          { key: "driver_label", label: t("f.driver") },
          { key: "reg_no", label: t("f.vehicle"), type: "mono" },
          { key: "given_on", label: t("adv.f.given_on"), type: "date" },
          { key: "purpose", label: t("adv.f.purpose") },
          { key: "amount", label: t("f.amount"), type: "number", format: money },
          { key: "spent", label: t("adv.f.spent"), type: "number", format: money },
          { key: "balance_label", label: t("adv.f.balance"), type: "number", format: money },
          { key: "days_open", label: t("adv.f.days_open"), type: "number" },
          { key: "status", label: t("f.status"), type: "badge", labels: statuses, tones: { OPEN: "warning", SETTLED: "success" } },
        ]}
        rowActions={[
          { key: "view", label: t("view"), icon: <Eye className="size-4" />, onClick: view },
          // A settled advance opened again to correct it (2026-12-03), with the reason.
          ...(canApprove ? [{ key: "reopen", label: t("fix.reopen"), icon: <Undo2 className="size-4" />, onClick: (r) => setReopening(r), disabled: (r) => r.status !== "SETTLED" }] : []),
        ]}
      />

      {giving ? (
        <Modal open onOpenChange={(n) => !n && setGiving(null)} title={t("adv.new")} description={t("adv.new_hint")}>
          <div className="flex flex-col gap-3">
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("f.driver")} *
              <Select
                value={giving.driver_id}
                onValueChange={(v) => setGiving((g) => ({ ...g, driver_id: v, vehicle_id: vehicles.find((x) => x.driver_id === v)?.id ?? g.vehicle_id, warning: null }))}
                options={drivers.map((x) => ({ value: x.id, label: `${x.name} (${t(`opt.driver_type.${x.driver_type}`)})` }))}
                placeholder={t("adv.pick_driver")}
              />
            </label>
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("f.vehicle")}
              <Select value={giving.vehicle_id} onValueChange={(v) => setGiving((g) => ({ ...g, vehicle_id: v }))} options={vehicles.map((v) => ({ value: v.id, label: `${v.reg_no} — ${v.name}` }))} placeholder={t("trip.pick_vehicle")} />
            </label>
            <div className="grid gap-3 sm:grid-cols-2">
              <label className="flex flex-col gap-1.5 text-sm font-semibold">
                {t("adv.f.given_on")} *
                <DatePicker value={giving.given_on} onChange={(v) => v && setGiving((g) => ({ ...g, given_on: v }))} />
              </label>
              <label className="flex flex-col gap-1.5 text-sm font-semibold">
                {t("f.amount")} *
                <Input type="number" step="0.01" value={giving.amount} onChange={(e) => setGiving((g) => ({ ...g, amount: e.target.value }))} />
              </label>
              <label className="flex flex-col gap-1.5 text-sm font-semibold">
                {t("cost.f.method")} *
                <Select value={giving.payment_method} onValueChange={(v) => setGiving((g) => ({ ...g, payment_method: v }))} options={METHODS.map((m) => ({ value: m, label: t(`cost.method.${m}`) }))} />
              </label>
              <label className="flex flex-col gap-1.5 text-sm font-semibold">
                {t("cost.f.ref")}
                <Input value={giving.payment_ref} onChange={(e) => setGiving((g) => ({ ...g, payment_ref: e.target.value }))} />
              </label>
            </div>
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("adv.f.purpose")}
              <Input value={giving.purpose} onChange={(e) => setGiving((g) => ({ ...g, purpose: e.target.value }))} placeholder={t("adv.purpose_hint")} />
            </label>
            {giving.warning ? <p className="rounded-md bg-warning-subtle px-3 py-2 text-sm text-warning">{giving.warning}</p> : null}
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setGiving(null)}>
                {t("bill.close")}
              </Button>
              <Button onClick={() => give(Boolean(giving.warning))} disabled={busy || !giving.driver_id || !giving.amount}>
                <HandCoins /> {giving.warning ? t("adv.give_anyway") : t("adv.give")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}

      {d ? (
        <Modal open onOpenChange={(n) => !n && setOpen(null)} title={`${d.advance_no} — ${d.driver}`} className="max-h-[92vh] max-w-4xl overflow-y-auto">
          <div className="flex flex-col gap-4 text-sm">
            <dl className="grid gap-3 sm:grid-cols-4">
              {[
                [t("adv.f.given_on"), when(d.given_on)],
                [t("f.vehicle"), d.reg_no ?? "—"],
                [t("cost.f.method"), `${t(`cost.method.${d.payment_method}`)}${d.payment_ref ? ` · ${d.payment_ref}` : ""}`],
                [t("f.status"), statuses[d.status]],
              ].map(([label, value]) => (
                <div key={label} className="border-b border-border pb-2">
                  <dt className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{label}</dt>
                  <dd>{value}</dd>
                </div>
              ))}
            </dl>
            {d.purpose ? <p className="text-foreground-muted">{d.purpose}</p> : null}

            <p className="text-xs text-foreground-muted">{editable ? t("adv.tick_hint") : t("adv.ticked_hint")}</p>
            <div className="grid gap-3 lg:grid-cols-2">
              <TickList
                title={t("adv.fuel_title")}
                items={editable ? allFuel : d.fuel}
                picked={open.fuel}
                onToggle={toggle("fuel")}
                disabled={!editable}
                render={(f) => (
                  <>
                    {when(f.at)} · <span className="font-mono">{f.reg_no}</span> · {Number(f.litres)} {f.station ? `· ${f.station}` : ""}
                  </>
                )}
              />
              <TickList
                title={t("adv.expense_title")}
                items={editable ? allExpenses : d.expenses}
                picked={open.expenses}
                onToggle={toggle("expenses")}
                disabled={!editable}
                render={(e) => (
                  <>
                    <span className="font-mono">{e.trip_no}</span> · {expenseKinds(e.kind)} {e.note ? `· ${e.note}` : ""}
                  </>
                )}
              />
            </div>
            {editable && dirty ? (
              <div className="flex justify-end">
                <Button onClick={() => step(() => advanceSave(d.advance_no, { fuel_ids: open.fuel, expense_ids: open.expenses }), t("adv.ticks_saved"))} disabled={busy}>
                  <Save /> {t("adv.save_ticks")}
                </Button>
              </div>
            ) : null}

            <section className="rounded-md border border-border">
              <p className="border-b border-border bg-surface-muted px-3 py-2 font-semibold">{t("adv.lines_title")}</p>
              <table className="w-full">
                <tbody>
                  {d.lines.length === 0 ? (
                    <tr>
                      <td className="px-3 py-3 text-xs text-foreground-muted">—</td>
                    </tr>
                  ) : null}
                  {d.lines.map((l) => (
                    <tr key={l.id} className="border-b border-border last:border-0">
                      <td className="px-3 py-2">{when(l.spent_on)}</td>
                      <td className="px-3 py-2">{kinds[l.kind]}</td>
                      <td className="px-3 py-2 text-foreground-muted">{l.note}</td>
                      <td className="px-3 py-2">
                        {l.receipt_photo_id ? (
                          <a href={`/api/files/${l.receipt_photo_id}/download`} target="_blank" rel="noreferrer" className="text-brand hover:underline">
                            {t("adv.receipt")}
                          </a>
                        ) : null}
                      </td>
                      <td className="px-3 py-2 text-right font-semibold tabular-nums">{money(l.amount)}</td>
                      <td className="w-10 px-2">
                        {editable ? (
                          <Button variant="ghost" size="icon" aria-label={t("adv.remove_line")} onClick={() => step(() => advanceLineRemove(d.advance_no, l.id))} disabled={busy}>
                            <Trash2 className="size-4" />
                          </Button>
                        ) : null}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {editable ? (
                <div className="grid items-end gap-3 border-t border-border p-3 sm:grid-cols-[9rem_9rem_8rem_1fr]">
                  <label className="flex flex-col gap-1.5 font-semibold">
                    {t("adv.f.spent_on")}
                    <DatePicker value={open.line.spent_on} onChange={(v) => v && setOpen((o) => ({ ...o, line: { ...o.line, spent_on: v } }))} />
                  </label>
                  <label className="flex flex-col gap-1.5 font-semibold">
                    {t("f.kind")}
                    <Select value={open.line.kind} onValueChange={(v) => setOpen((o) => ({ ...o, line: { ...o.line, kind: v } }))} options={LINE_KINDS.map((k) => ({ value: k, label: kinds[k] }))} />
                  </label>
                  <label className="flex flex-col gap-1.5 font-semibold">
                    {t("f.amount")}
                    <Input type="number" step="0.01" value={open.line.amount} onChange={(e) => setOpen((o) => ({ ...o, line: { ...o.line, amount: e.target.value } }))} />
                  </label>
                  <label className="flex flex-col gap-1.5 font-semibold">
                    {t("f.remarks")}
                    <Input value={open.line.note} onChange={(e) => setOpen((o) => ({ ...o, line: { ...o.line, note: e.target.value } }))} />
                  </label>
                  <div className="sm:col-span-3">
                    <PhotoInput label={t("adv.receipt")} value={open.line.receipt_photo_id} onChange={(id) => setOpen((o) => ({ ...o, line: { ...o.line, receipt_photo_id: id } }))} required={false} hint={t("adv.receipt_hint")} />
                  </div>
                  <Button
                    variant="outline"
                    onClick={() => step(() => advanceLine(d.advance_no, open.line))}
                    disabled={busy || !open.line.amount}
                  >
                    <Plus /> {t("adv.add_line")}
                  </Button>
                </div>
              ) : null}
            </section>

            <div className="flex flex-wrap items-center justify-end gap-6 rounded-md bg-surface-muted px-4 py-3">
              <div>
                <p className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{t("f.amount")}</p>
                <p className="text-lg font-semibold tabular-nums">{money(d.amount)}</p>
              </div>
              <div>
                <p className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{t("adv.f.spent")}</p>
                <p className="text-lg font-semibold tabular-nums">{money(d.status === "OPEN" ? tickedTotal : d.spent)}</p>
              </div>
              <div>
                <p className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{t("adv.f.balance")}</p>
                <p className="text-lg">
                  <Balance value={d.status === "OPEN" ? Number(d.amount) - tickedTotal : d.balance} t={t} />
                </p>
              </div>
            </div>

            {d.status === "OPEN" && canApprove ? (
              <section className="flex flex-col gap-3 rounded-md border border-border p-3">
                <p className="font-semibold">{t("adv.settle_title")}</p>
                <p className="text-xs text-foreground-muted">{t("adv.settle_hint")}</p>
                <div className="grid gap-3 sm:grid-cols-[10rem_1fr]">
                  <label className="flex flex-col gap-1.5 font-semibold">
                    {t("adv.f.settled_on")}
                    <DatePicker value={open.settle.settled_on} onChange={(v) => v && setOpen((o) => ({ ...o, settle: { ...o.settle, settled_on: v } }))} />
                  </label>
                  <label className="flex flex-col gap-1.5 font-semibold">
                    {t("adv.f.settle_note")}
                    <Textarea rows={1} value={open.settle.note} onChange={(e) => setOpen((o) => ({ ...o, settle: { ...o.settle, note: e.target.value } }))} />
                  </label>
                </div>
                <div className="flex justify-end">
                  <Button onClick={() => step(() => advanceSettle(d.advance_no, open.settle), t("adv.settled"))} disabled={busy || dirty}>
                    <CheckCheck /> {t("adv.settle")}
                  </Button>
                </div>
                {dirty ? <p className="text-right text-xs text-warning">{t("adv.save_first")}</p> : null}
              </section>
            ) : null}
            {d.status === "SETTLED" ? (
              <p className="text-foreground-muted">
                {t("adv.settled_line", { date: when(d.settled_on) })}
                {d.settle_note ? ` — ${d.settle_note}` : ""}
              </p>
            ) : null}
          </div>
        </Modal>
      ) : null}
      {reopening ? (
        <ReasonDialog
          title={t("fix.reopen_title", { no: reopening.advance_no })}
          description={t("fix.reopen_advance_hint")}
          confirmLabel={t("fix.reopen")}
          danger={false}
          run={(reason) => advanceReopen(reopening.advance_no, reason)}
          onClose={() => setReopening(null)}
          onDone={async () => {
            setReopening(null);
            await reload();
          }}
        />
      ) : null}
    </>
  );
}

export { AdvancesBoard };
