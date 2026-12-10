"use client";

import { useState, useTransition } from "react";
import { Banknote, BadgeCheck, Calculator, Pencil, Send, Undo2 } from "lucide-react";
import { RecordsGrid } from "@/components/erp/records-grid";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import {
  driverPay as loadDriverPay,
  driverPayGenerate,
  driverPayroll,
  driverPayStep,
  rentalBills as loadRentalBills,
  rentalBillsGenerate,
  rentalBillStep,
  rentalBillUpdate,
  rentalBillReopen,
  driverPayReopen,
} from "@/app/(app)/transport/[screen]/actions";
import { ReasonDialog } from "./corrections";
import { money } from "./shared";

const STATUS_TONES = { DRAFT: "warning", APPROVED: "info", PAID: "success" };
const METHODS = ["CASH", "BKASH", "NAGAD", "BANK"];
const today = () => new Date().toISOString().slice(0, 10);

/** The month bar both screens share: the month, "Work out" and the totals. */
function MonthBar({ month, onMonth, onWork, busy, canWork, totals, hint }) {
  const t = useT("transport");
  return (
    <section className="flex flex-wrap items-end gap-3 rounded-lg border border-border bg-surface p-4">
      <label className="flex w-48 flex-col gap-1.5 text-[13px] font-semibold">
        {t("cost.month")}
        <Input type="month" value={month} onChange={(e) => e.target.value && onMonth(e.target.value)} />
      </label>
      {canWork ? (
        <Button onClick={onWork} disabled={busy}>
          <Calculator /> {t("cost.work_out")}
        </Button>
      ) : null}
      {/* What "Calculate" does, in a line (user asked, 2026-12-02). */}
      <p className="max-w-md text-xs text-foreground-muted">{hint}</p>
      <div className="ml-auto flex flex-wrap gap-6 text-sm">
        {totals.map(([label, value]) => (
          <div key={label}>
            <p className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{label}</p>
            <p className="text-lg font-semibold tabular-nums">{value}</p>
          </div>
        ))}
      </div>
    </section>
  );
}

/**
 * Transport → Rental Bills (AnnotechERP 39, step 3). A month's bill per
 * running contract, worked out from the contract's billing type (km, day,
 * monthly with extra km, trip) and the vehicle's daily duties, less the fines
 * its vendor pays; the vendor's own bill no and amount are entered beside it
 * to compare. Approved, then paid. The rental drivers' night bill and OT are
 * in Driver Pay, not here.
 *
 * @param {{ initial: object, canManage: boolean, canApprove: boolean }} props
 */
function RentalBills({ initial, canManage, canApprove }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [data, setData] = useState(initial);
  const [editing, setEditing] = useState(null);
  const [reopening, setReopening] = useState(null);
  const [busy, startTransition] = useTransition();
  const fail = (r) => toast.add({ title: Object.values(r.errors ?? {})[0]?.[0] ?? r.message, type: "danger" });
  const run = (fn, done) =>
    startTransition(async () => {
      const r = await fn();
      if (r.status !== "ok") return fail(r);
      done?.(r);
      const list = await loadRentalBills(data.month);
      if (list.status === "ok") setData(list.data);
    });

  return (
    <div className="flex flex-col gap-4" aria-busy={busy || undefined}>
      <MonthBar
        month={data.month}
        busy={busy}
        canWork={canManage}
        onMonth={(m) => run(() => loadRentalBills(m), (r) => setData(r.data))}
        onWork={() => run(() => rentalBillsGenerate(data.month), (r) => toast.add({ title: t("cost.worked", { n: r.data.made }), type: "success" }))}
        hint={t("cost.rental_hint")}
        totals={[
          [t("cost.bills"), data.rows.length],
          [t("cost.total"), money(data.rows.reduce((n, r) => n + Number(r.total), 0))],
        ]}
      />
      <RecordsGrid
        exportName={`rental-bills-${data.month}`}
        rows={data.rows}
        header={{ title: t("cost.rental_title", { count: data.rows.length }), exportLabel: t("bill.excel") }}
        emptyText={t("cost.rental_empty")}
        columns={[
          { key: "bill_no", label: t("cost.f.bill_no"), type: "mono" },
          { key: "vendor", label: t("f.vendor") },
          { key: "reg_no", label: t("f.vehicle"), type: "mono" },
          { key: "billing_type", label: t("f.billing_type"), type: "badge", labels: Object.fromEntries(["KM", "DAY", "MONTHLY", "TRIP"].map((b) => [b, t(`opt.billing.${b}`)])) },
          { key: "days", label: t("cost.f.days"), type: "number" },
          { key: "km", label: t("cost.f.km"), type: "number", grouping: true },
          { key: "trips", label: t("cost.f.trips"), type: "number" },
          { key: "base_amount", label: t("cost.f.base"), type: "number", format: money },
          { key: "extra_amount", label: t("cost.f.extra"), type: "number", format: money },
          { key: "fines", label: t("cost.f.fines"), type: "number", format: money },
          { key: "total", label: t("cost.total"), type: "number", format: money },
          { key: "vendor_amount", label: t("cost.f.vendor_amount"), type: "number", format: money },
          { key: "difference", label: t("cost.f.difference"), type: "number", format: money },
          { key: "status", label: t("f.status"), type: "badge", labels: Object.fromEntries(["DRAFT", "APPROVED", "PAID"].map((s) => [s, t(`cost.status.${s}`)])), tones: STATUS_TONES },
        ]}
        rowActions={[
          ...(canManage
            ? [{ key: "edit", label: t("cost.vendor_bill"), icon: <Pencil className="size-4" />, onClick: (r) => setEditing({ row: r, vendor_bill_no: r.vendor_bill_no ?? "", vendor_amount: r.vendor_amount ?? "" }), disabled: (r) => r.status === "PAID" }]
            : []),
          ...(canApprove
            ? [
                { key: "approve", label: t("cost.approve"), icon: <BadgeCheck className="size-4" />, onClick: (r) => run(() => rentalBillStep(r.bill_no, "approve")), disabled: (r) => r.status !== "DRAFT" },
                { key: "pay", label: t("cost.mark_paid"), icon: <Banknote className="size-4" />, onClick: (r) => run(() => rentalBillStep(r.bill_no, "pay", { paid_on: today() })), disabled: (r) => r.status !== "APPROVED" },
                // One step back with the reason (2026-12-03): Paid → Approved, Approved → Draft — to correct the month.
                { key: "reopen", label: t("fix.take_back"), icon: <Undo2 className="size-4" />, onClick: (r) => setReopening(r), disabled: (r) => r.status === "DRAFT" },
              ]
            : []),
        ]}
      />
      {reopening ? (
        <ReasonDialog
          title={t("fix.take_back_title", { no: reopening.bill_no })}
          description={t(reopening.status === "PAID" ? "fix.take_back_paid" : "fix.take_back_approved")}
          confirmLabel={t("fix.take_back")}
          run={(reason) => rentalBillReopen(reopening.bill_no, reason)}
          onClose={() => setReopening(null)}
          onDone={() => {
            setReopening(null);
            run(async () => ({ status: "ok" }));
          }}
        />
      ) : null}
      {editing ? (
        <Modal open onOpenChange={(n) => !n && setEditing(null)} title={t("cost.vendor_bill_title", { no: editing.row.bill_no })}>
          <div className="flex flex-col gap-3">
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("cost.f.vendor_bill_no")}
              <Input value={editing.vendor_bill_no} onChange={(e) => setEditing((s) => ({ ...s, vendor_bill_no: e.target.value }))} />
            </label>
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("cost.f.vendor_amount")}
              <Input type="number" step="0.01" value={editing.vendor_amount} onChange={(e) => setEditing((s) => ({ ...s, vendor_amount: e.target.value }))} />
            </label>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setEditing(null)}>
                {t("bill.close")}
              </Button>
              <Button
                disabled={busy}
                onClick={() => run(() => rentalBillUpdate(editing.row.bill_no, { vendor_bill_no: editing.vendor_bill_no || null, vendor_amount: editing.vendor_amount === "" ? null : editing.vendor_amount }), () => setEditing(null))}
              >
                {t("save")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}
    </div>
  );
}

/**
 * Transport → Driver Pay (AnnotechERP 39, step 3; plan §10.6). Each driver's
 * month added up from his ended trips and closed daily duties — night bill,
 * holiday pay, OT — then approved. A rental driver is paid directly, apart
 * from the vendor's bill: the day, the way (cash, bKash, Nagad, bank) and a
 * reference are kept. A company driver's is sent to HR Payroll (step 5):
 * "Send to Payroll" files his approved night bill and holiday pay, and the
 * fines he pays, on the month's pay period.
 *
 * @param {{ initial: object, canManage: boolean, canApprove: boolean }} props
 */
function DriverPay({ initial, canManage, canApprove }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [data, setData] = useState(initial);
  const [paying, setPaying] = useState(null);
  const [sent, setSent] = useState(null);
  const [reopening, setReopening] = useState(null);
  const [busy, startTransition] = useTransition();
  const fail = (r) => toast.add({ title: Object.values(r.errors ?? {})[0]?.[0] ?? r.message, type: "danger" });
  const companyReady = data.rows.some((r) => r.driver_type === "COMPANY" && r.status !== "DRAFT");
  const run = (fn, done) =>
    startTransition(async () => {
      const r = await fn();
      if (r.status !== "ok") return fail(r);
      done?.(r);
      const list = await loadDriverPay(data.month);
      if (list.status === "ok") setData(list.data);
    });

  return (
    <div className="flex flex-col gap-4" aria-busy={busy || undefined}>
      <MonthBar
        month={data.month}
        busy={busy}
        canWork={canManage}
        onMonth={(m) => run(() => loadDriverPay(m), (r) => setData(r.data))}
        onWork={() => run(() => driverPayGenerate(data.month), (r) => toast.add({ title: t("cost.worked", { n: r.data.made }), type: "success" }))}
        hint={t("cost.pay_hint")}
        totals={[
          [t("cost.drivers"), data.rows.length],
          [t("cost.total"), money(data.rows.reduce((n, r) => n + Number(r.total), 0))],
        ]}
      />
      {canApprove ? (
        <section className="flex flex-wrap items-center gap-3 rounded-lg border border-border bg-surface px-4 py-3 text-sm">
          <Button variant="outline" onClick={() => run(() => driverPayroll(data.month), (r) => setSent(r.data.sent))} disabled={busy || !companyReady}>
            <Send /> {t("payroll.send")}
          </Button>
          <p className="max-w-2xl text-xs text-foreground-muted">{t("payroll.hint")}</p>
        </section>
      ) : null}
      {sent ? (
        <section className="flex flex-col gap-1 rounded-lg border border-success/40 bg-success-subtle px-4 py-3 text-sm text-success">
          <p className="font-semibold">{t("payroll.sent", { period: sent.period, pays: sent.pays, fines: sent.fines, allowance: money(sent.allowance), deduction: money(sent.deduction) })}</p>
          {sent.no_employee.length ? <p className="text-warning">{t("payroll.no_employee", { names: sent.no_employee.join(", ") })}</p> : null}
          {sent.overlaps.length ? <p className="text-warning">{t("payroll.overlaps", { list: sent.overlaps.map((o) => `${o.driver} (${o.date})`).join(", ") })}</p> : null}
        </section>
      ) : null}
      <RecordsGrid
        exportName={`driver-pay-${data.month}`}
        rows={data.rows}
        header={{ title: t("cost.pay_title", { count: data.rows.length }), exportLabel: t("bill.excel") }}
        emptyText={t("cost.pay_empty")}
        columns={[
          { key: "driver_code", label: t("f.driver_code"), type: "mono" },
          { key: "driver", label: t("f.driver") },
          { key: "driver_type", label: t("f.driver_type"), type: "badge", labels: { COMPANY: t("opt.driver_type.COMPANY"), RENTAL: t("opt.driver_type.RENTAL") } },
          { key: "vendor", label: t("f.vendor") },
          { key: "trips", label: t("cost.f.trips"), type: "number" },
          { key: "duties", label: t("cost.f.days"), type: "number" },
          { key: "night_bill", label: t("f.night_bill_amount"), type: "number", format: money },
          { key: "holiday_bill", label: t("f.holiday_duty_amount"), type: "number", format: money },
          { key: "ot_hours", label: t("cost.f.ot_hours"), type: "number" },
          { key: "ot_amount", label: t("cost.f.ot_amount"), type: "number", format: money },
          { key: "total", label: t("cost.total"), type: "number", format: money },
          { key: "status", label: t("f.status"), type: "badge", labels: Object.fromEntries(["DRAFT", "APPROVED", "PAID"].map((s) => [s, t(`cost.status.${s}`)])), tones: STATUS_TONES },
          { key: "payment_method", label: t("cost.f.method"), type: "badge", labels: Object.fromEntries(METHODS.map((m) => [m, t(`cost.method.${m}`)])) },
          { key: "payroll_sent_at", label: t("payroll.sent_at"), type: "datetime" },
        ]}
        rowActions={
          canApprove
            ? [
                { key: "approve", label: t("cost.approve"), icon: <BadgeCheck className="size-4" />, onClick: (r) => run(() => driverPayStep(r.id, "approve")), disabled: (r) => r.status !== "DRAFT" },
                // A company driver is paid with his salary (Send to Payroll); a rental driver directly.
                { key: "pay", label: t("cost.pay_driver"), icon: <Banknote className="size-4" />, onClick: (r) => setPaying({ row: r, payment_method: "CASH", payment_ref: "", paid_on: today() }), disabled: (r) => r.status !== "APPROVED" || r.driver_type === "COMPANY" },
                { key: "reopen", label: t("fix.take_back"), icon: <Undo2 className="size-4" />, onClick: (r) => setReopening(r), disabled: (r) => r.status === "DRAFT" || Boolean(r.payroll_sent_at) },
              ]
            : []
        }
      />
      {reopening ? (
        <ReasonDialog
          title={t("fix.take_back_title", { no: `${reopening.driver} · ${data.month}` })}
          description={t(reopening.status === "PAID" ? "fix.take_back_paid" : "fix.take_back_approved")}
          confirmLabel={t("fix.take_back")}
          run={(reason) => driverPayReopen(reopening.id, reason)}
          onClose={() => setReopening(null)}
          onDone={() => {
            setReopening(null);
            run(async () => ({ status: "ok" }));
          }}
        />
      ) : null}
      {paying ? (
        <Modal open onOpenChange={(n) => !n && setPaying(null)} title={t("cost.pay_title_one", { driver: paying.row.driver, amount: money(paying.row.total) })}>
          <div className="flex flex-col gap-3">
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("cost.f.method")} *
              <Select value={paying.payment_method} onValueChange={(v) => setPaying((s) => ({ ...s, payment_method: v }))} options={METHODS.map((m) => ({ value: m, label: t(`cost.method.${m}`) }))} />
            </label>
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("cost.f.ref")}
              <Input value={paying.payment_ref} onChange={(e) => setPaying((s) => ({ ...s, payment_ref: e.target.value }))} />
            </label>
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("cost.f.paid_on")}
              <Input type="date" value={paying.paid_on} onChange={(e) => setPaying((s) => ({ ...s, paid_on: e.target.value }))} />
            </label>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setPaying(null)}>
                {t("bill.close")}
              </Button>
              <Button disabled={busy} onClick={() => run(() => driverPayStep(paying.row.id, "pay", { payment_method: paying.payment_method, payment_ref: paying.payment_ref || null, paid_on: paying.paid_on }), () => setPaying(null))}>
                <Banknote /> {t("cost.pay_driver")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}
    </div>
  );
}

export { RentalBills, DriverPay };
