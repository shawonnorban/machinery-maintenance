"use client";

import { useState, useTransition } from "react";
import { Car, Eye, Receipt, Truck, Wrench, X } from "lucide-react";
import { cn } from "@/lib/utils";
import { SearchingData } from "@/components/erp/searching-data";
import { RecordsGrid } from "@/components/erp/records-grid";
import { Modal } from "@/components/ui/modal";
import { FormattedDateTime } from "@/components/ui/formatted-date-time";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { bills as loadBills, bill as loadBill, billSummary as loadSummary } from "@/app/(app)/transport/[screen]/actions";

const money = (value) => Number(value ?? 0).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/** The tabs, in order: three ways to group the bills, then the single bills. */
const TABS = [
  { key: "reg_no", icon: Car, filter: "vehicle" },
  { key: "vehicle", icon: Truck, filter: "vehicle_name" },
  { key: "workshop", icon: Wrench, filter: "workshop" },
  { key: "bills", icon: Receipt },
];

/**
 * Transport → Maintenance Bills (AnnotechERP 39). Management keeps the bills
 * by vehicle (user, 2026-12-02), so the screen opens grouped by registration
 * number; the tabs switch, in place, to the vehicle (model / name — every
 * "HIACE (Microbus)" together), the workshop, or the single bills. Each group
 * shows its bills, vehicles, workshops, amount, average and first / last
 * bill; View on a group opens the Bills tab narrowed to it (the chip clears
 * that), and View on a bill opens it with its lines. Searching Data narrows
 * every tab alike.
 */
function MaintenanceBills({ initial, vehicles }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [tab, setTab] = useState("reg_no");
  const [filters, setFilters] = useState({ vehicle: "", from: "", to: "", q: "" });
  const [drill, setDrill] = useState(null); // {filter, key, by} — the group the Bills tab is narrowed to
  const [groups, setGroups] = useState(initial);
  const [list, setList] = useState(null);
  const [open, setOpen] = useState(null);
  const [pending, startTransition] = useTransition();

  function load(nextTab, nextFilters, nextDrill) {
    startTransition(async () => {
      const result =
        nextTab === "bills"
          ? await loadBills({ ...nextFilters, ...(nextDrill ? { [nextDrill.filter]: nextDrill.key } : {}) })
          : await loadSummary(nextTab, nextFilters);
      if (result.status !== "ok") {
        toast.add({ title: result.message, type: "danger" });
        return;
      }
      if (nextTab === "bills") setList(result.data);
      else setGroups(result.data);
    });
  }

  function switchTab(next) {
    if (next === tab) return;
    setTab(next);
    setDrill(null);
    load(next, filters, null);
  }

  function search(values) {
    setFilters(values);
    load(tab, values, drill);
  }

  function openGroup(row) {
    const at = TABS.find((x) => x.key === tab);
    const next = { filter: at.filter, key: row.key, by: tab };
    setDrill(next);
    setTab("bills");
    load("bills", filters, next);
  }

  function clearDrill() {
    setDrill(null);
    load("bills", filters, null);
  }

  function view(row) {
    startTransition(async () => {
      const result = await loadBill(row.id);
      if (result.status === "ok") setOpen(result.data);
      else toast.add({ title: result.message, type: "danger" });
    });
  }

  const current = tab === "bills" ? list : groups;
  const summary = current
    ? [
        [t("bill.bills"), current.summary.bills.toLocaleString("en-US")],
        [t("bill.vehicles"), current.summary.vehicles.toLocaleString("en-US")],
        [t("bill.amount"), money(current.summary.amount)],
      ]
    : [];

  const billColumns = [
    { key: "bill_date", label: t("f.bill_date"), type: "date" },
    { key: "reg_no", label: t("f.reg_no"), type: "mono" },
    { key: "vehicle", label: t("f.vehicle_name") },
    { key: "bill_no", label: t("f.bill_no") },
    { key: "workshop_name", label: t("f.workshop") },
    { key: "lines", label: t("bill.lines"), type: "number" },
    { key: "total_amount", label: t("f.amount"), type: "number", format: money },
  ];

  const groupColumns = [
    { key: "key", label: t(`bill.by.${tab}`), type: tab === "reg_no" ? "mono" : undefined },
    ...(tab === "workshop" ? [] : [{ key: "detail", label: tab === "reg_no" ? t("f.vehicle_name") : t("f.reg_no") }]),
    { key: "bills", label: t("bill.bills"), type: "number" },
    tab === "workshop" ? { key: "vehicles", label: t("bill.vehicles"), type: "number" } : { key: "workshops", label: t("bill.workshops"), type: "number" },
    { key: "amount", label: t("f.amount"), type: "number", format: money },
    { key: "average", label: t("bill.average"), type: "number", format: money },
    { key: "first_date", label: t("bill.first"), type: "date" },
    { key: "last_date", label: t("bill.last"), type: "date" },
  ];

  return (
    <div className="flex flex-col gap-4">
      <SearchingData
        title={t("bill.filters")}
        values={filters}
        onSearch={search}
        onRefresh={() => load(tab, filters, drill)}
        inline
        fields={[
          { name: "vehicle", label: t("bill.vehicle"), type: "select", options: vehicles },
          { name: "from", label: t("bill.from"), type: "date" },
          { name: "to", label: t("bill.to"), type: "date" },
          { name: "q", label: t("bill.search"), placeholder: t("bill.search") },
        ]}
      />

      <div role="tablist" className="flex gap-1 overflow-x-auto border-b border-border">
        {TABS.map(({ key, icon: Icon }) => (
          <button
            key={key}
            type="button"
            role="tab"
            aria-selected={tab === key}
            onClick={() => switchTab(key)}
            className={cn(
              "-mb-px flex shrink-0 items-center gap-2 border-b-2 px-3.5 py-2.5 text-sm font-semibold whitespace-nowrap transition-colors",
              tab === key ? "border-brand text-brand" : "border-transparent text-foreground-muted hover:border-border-strong hover:text-foreground",
            )}
          >
            <Icon className="size-4" />
            {t(`bill.tabs.${key}`)}
          </button>
        ))}
      </div>

      <div className={cn("grid gap-3 sm:grid-cols-3 transition-opacity", pending && "opacity-60")} aria-busy={pending || undefined}>
        {summary.map(([label, value]) => (
          <div key={label} className="rounded-lg border border-border bg-surface px-4 py-3">
            <p className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{label}</p>
            <p className="mt-1 text-xl font-semibold text-foreground tabular-nums">{value}</p>
          </div>
        ))}
      </div>

      {tab === "bills" && drill ? (
        <div className="flex">
          <span className="inline-flex items-center gap-2 rounded-full bg-brand-subtle px-3 py-1 text-sm font-medium text-brand">
            {t(`bill.by.${drill.by}`)}: {drill.key}
            <button type="button" onClick={clearDrill} aria-label={t("bill.clear")} className="rounded-full hover:bg-brand/10">
              <X className="size-3.5" />
            </button>
          </span>
        </div>
      ) : null}

      {tab === "bills" ? (
        list ? (
          <>
            {list.limited ? <p className="text-sm text-warning">{t("bill.limited", { count: list.rows.length })}</p> : null}
            <RecordsGrid
              key={`bills-${drill?.key ?? ""}`}
              exportName="maintenance-bills"
              rows={list.rows}
              header={{ title: t("bill.title", { count: list.summary.bills }), exportLabel: t("bill.excel") }}
              emptyText={t("bill.empty")}
              columns={billColumns}
              rowActions={[{ key: "view", label: t("view"), icon: <Eye className="size-4" />, onClick: view }]}
            />
          </>
        ) : null
      ) : (
        <RecordsGrid
          key={`groups-${tab}`}
          exportName={`maintenance-bills-by-${tab}`}
          rows={groups.rows.map((row) => ({ ...row, id: row.key }))}
          header={{ title: t(`bill.group_title.${tab}`, { count: groups.summary.groups }), exportLabel: t("bill.excel") }}
          emptyText={t("bill.empty")}
          columns={groupColumns}
          rowActions={[{ key: "view", label: t("view"), icon: <Eye className="size-4" />, onClick: openGroup }]}
        />
      )}

      <Modal
        open={open !== null}
        onOpenChange={(next) => !next && setOpen(null)}
        title={open ? t("bill.detail", { no: open.bill_no, vehicle: open.reg_no }) : ""}
        description={open ? `${open.vehicle} · ${open.workshop_name ?? ""}` : undefined}
        className="max-w-3xl"
      >
        {open ? (
          <div className="flex flex-col gap-3">
            <dl className="grid grid-cols-2 gap-x-6 gap-y-1 text-sm sm:grid-cols-4">
              <div>
                <dt className="text-foreground-muted">{t("f.bill_date")}</dt>
                <dd className="font-medium">
                  <FormattedDateTime value={open.bill_date} mode="date" />
                </dd>
              </div>
              <div>
                <dt className="text-foreground-muted">{t("f.month_of")}</dt>
                <dd className="font-medium">{open.month_of ?? t("none")}</dd>
              </div>
              <div>
                <dt className="text-foreground-muted">{t("f.paid_by")}</dt>
                <dd className="font-medium">{t(`opt.paid_by.${open.paid_by}`)}</dd>
              </div>
              <div>
                <dt className="text-foreground-muted">{t("bill.total")}</dt>
                <dd className="font-semibold tabular-nums">{money(open.total_amount)}</dd>
              </div>
            </dl>
            <div className="overflow-x-auto rounded-md border border-border">
              <table className="w-full text-sm">
                <thead className="bg-surface-muted text-left text-xs font-semibold text-foreground-muted uppercase">
                  <tr>
                    <th className="px-3 py-2">{t("f.line_no")}</th>
                    <th className="px-3 py-2">{t("f.item")}</th>
                    <th className="px-3 py-2 text-right">{t("f.quantity")}</th>
                    <th className="px-3 py-2">{t("f.unit")}</th>
                    <th className="px-3 py-2 text-right">{t("f.amount")}</th>
                  </tr>
                </thead>
                <tbody>
                  {open.lines.map((line) => (
                    <tr key={line.line_no} className="border-t border-border">
                      <td className="px-3 py-1.5 text-foreground-muted tabular-nums">{line.line_no}</td>
                      <td className="px-3 py-1.5">{line.item_name}</td>
                      <td className="px-3 py-1.5 text-right tabular-nums">{line.quantity === null ? "" : Number(line.quantity)}</td>
                      <td className="px-3 py-1.5">{line.unit ?? ""}</td>
                      <td className="px-3 py-1.5 text-right tabular-nums">{money(line.amount)}</td>
                    </tr>
                  ))}
                  <tr className="border-t border-border bg-surface-muted font-semibold">
                    <td className="px-3 py-1.5" colSpan={4}>
                      {t("bill.total")}
                    </td>
                    <td className="px-3 py-1.5 text-right tabular-nums">{money(open.total_amount)}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        ) : null}
      </Modal>
    </div>
  );
}

export { MaintenanceBills };
