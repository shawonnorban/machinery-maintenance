"use client";

import { useState, useTransition } from "react";
import { RefreshCw } from "lucide-react";
import { cn } from "@/lib/utils";
import { RecordsGrid } from "@/components/erp/records-grid";
import { DatePicker } from "@/components/ui/date-picker";
import { Button } from "@/components/ui/button";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { report as loadReport } from "@/app/(app)/transport/[screen]/actions";
import { money } from "./shared";

const KINDS = ["fuel", "maintenance", "rent", "driver_pay", "expenses", "fines", "papers", "depreciation"];
const num = (v) => (v === null || v === undefined ? "" : Number(v).toLocaleString("en-US"));

/** The span every report takes (this month so far unless picked), its extra choices, and the totals line. */
function SpanBar({ data, onLoad, busy, children, totals = [] }) {
  const t = useT("transport");
  const [from, setFrom] = useState(data.from);
  const [to, setTo] = useState(data.to);
  return (
    <section className="flex flex-wrap items-end gap-3 rounded-lg border border-border bg-surface p-4">
      <label className="flex w-44 flex-col gap-1.5 text-[13px] font-semibold">
        {t("rp.from")}
        <DatePicker value={from} onChange={(v) => v && setFrom(v)} />
      </label>
      <label className="flex w-44 flex-col gap-1.5 text-[13px] font-semibold">
        {t("rp.to")}
        <DatePicker value={to} onChange={(v) => v && setTo(v)} />
      </label>
      {children}
      <Button onClick={() => onLoad({ from, to })} disabled={busy}>
        <RefreshCw className={cn(busy && "animate-spin")} /> {t("rp.show")}
      </Button>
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

/** Loads a report again for a new span (and choices); keeps the last answer on failure. */
function useReport(kind, initial) {
  const toast = useToastManager();
  const [data, setData] = useState(initial);
  const [busy, startTransition] = useTransition();
  const load = (params) =>
    startTransition(async () => {
      const r = await loadReport(kind, params);
      if (r.status === "ok") setData(r.data);
      else toast.add({ title: r.message, type: "danger" });
    });
  return [data, load, busy];
}

/**
 * Transport → Reports → Cost Report (AnnotechERP 39, step 5). What each
 * vehicle cost over a span — fuel, maintenance, rent, the drivers' night bill,
 * holiday pay and OT, trip and road expenses, fines, papers and an own
 * vehicle's depreciation — its km and cost per km; or the same month by month.
 *
 * @param {{ initial: object }} props
 */
function CostReport({ initial }) {
  const t = useT("transport");
  const [data, load, busy] = useReport("costs", initial);
  const [by, setBy] = useState(initial.by);
  const kindCols = KINDS.map((k) => ({ key: k, label: t(`rp.kind.${k}`), type: "number", format: money }));
  const columns =
    data.by === "month"
      ? [{ key: "month", label: t("rp.month"), type: "mono" }, { key: "trips", label: t("rp.trips"), type: "number" }, { key: "km", label: t("rp.km"), type: "number", grouping: true }]
      : [
          { key: "reg_no", label: t("f.reg_no"), type: "mono" },
          { key: "vehicle", label: t("f.vehicle") },
          { key: "ownership", label: t("f.ownership"), type: "badge", labels: { OWN: t("opt.ownership.OWN"), RENTAL: t("opt.ownership.RENTAL") } },
          { key: "trips", label: t("rp.trips"), type: "number" },
          { key: "km", label: t("rp.km"), type: "number", grouping: true },
        ];

  return (
    <div className={cn("flex flex-col gap-4", busy && "opacity-60")} aria-busy={busy || undefined}>
      <SpanBar
        data={data}
        busy={busy}
        onLoad={(span) => load({ ...span, by })}
        totals={[
          [t("rp.km"), num(data.totals.km)],
          [t("rp.total"), money(data.totals.total)],
          [t("rp.per_km"), data.totals.per_km === null ? "—" : money(data.totals.per_km)],
        ]}
      >
        <div className="flex flex-col gap-1.5 text-[13px] font-semibold">
          {t("rp.by")}
          <div className="flex rounded-md border border-border p-0.5">
            {["vehicle", "month"].map((b) => (
              <button
                key={b}
                type="button"
                onClick={() => {
                  setBy(b);
                  load({ from: data.from, to: data.to, by: b });
                }}
                className={cn("rounded px-3 py-1.5 text-sm font-medium", by === b ? "bg-brand text-brand-foreground" : "text-foreground-muted hover:bg-surface-muted")}
              >
                {t(`rp.by_${b}`)}
              </button>
            ))}
          </div>
        </div>
      </SpanBar>
      <section className="grid gap-3 sm:grid-cols-4 lg:grid-cols-8">
        {KINDS.map((k) => (
          <div key={k} className="rounded-lg border border-border bg-surface p-3">
            <p className="text-xs font-semibold text-foreground-muted">{t(`rp.kind.${k}`)}</p>
            <p className="mt-1 text-base font-semibold tabular-nums">{money(data.totals[k])}</p>
          </div>
        ))}
      </section>
      <RecordsGrid
        key={data.by}
        exportName={`transport-costs-${data.by}-${data.from}-${data.to}`}
        rows={data.rows.map((r) => ({ ...r, id: r.vehicle_id ?? r.month }))}
        header={{ title: t("rp.cost_title", { count: data.rows.length }), exportLabel: t("bill.excel"), searchLabel: t("bill.filters") }}
        emptyText={t("rp.empty")}
        columns={[...columns, ...kindCols, { key: "total", label: t("rp.total"), type: "number", format: money }, { key: "per_km", label: t("rp.per_km"), type: "number", format: money }]}
      />
      <p className="text-xs text-foreground-muted">{t("rp.cost_note")}</p>
    </div>
  );
}

/** Transport → Reports → Fuel Efficiency: litres, amount, km and km a litre per vehicle against its norm. */
function FuelReport({ initial }) {
  const t = useT("transport");
  const [data, load, busy] = useReport("fuel", initial);
  return (
    <div className={cn("flex flex-col gap-4", busy && "opacity-60")} aria-busy={busy || undefined}>
      <SpanBar
        data={data}
        busy={busy}
        onLoad={load}
        totals={[
          [t("rp.litres"), num(data.rows.reduce((n, r) => n + r.litres, 0).toFixed(2))],
          [t("f.amount"), money(data.rows.reduce((n, r) => n + r.amount, 0))],
        ]}
      />
      <RecordsGrid
        exportName={`transport-fuel-${data.from}-${data.to}`}
        rows={data.rows.map((r) => ({ ...r, id: r.vehicle_id, state: r.km_per_litre !== null && r.norm !== null && r.km_per_litre < r.norm ? "LOW" : "OK" }))}
        header={{ title: t("rp.fuel_title", { count: data.rows.length }), exportLabel: t("bill.excel"), searchLabel: t("bill.filters") }}
        emptyText={t("rp.empty")}
        columns={[
          { key: "reg_no", label: t("f.reg_no"), type: "mono" },
          { key: "vehicle", label: t("f.vehicle") },
          { key: "fuel_type", label: t("f.fuel_type"), type: "badge", labels: Object.fromEntries(["OCTANE", "PETROL", "DIESEL", "CNG", "LPG", "ELECTRIC", "HYBRID"].map((f) => [f, t(`opt.fuel.${f}`)])) },
          { key: "fills", label: t("rp.fills"), type: "number" },
          { key: "litres", label: t("rp.litres"), type: "number" },
          { key: "amount", label: t("f.amount"), type: "number", format: money },
          { key: "km", label: t("rp.km"), type: "number", grouping: true },
          { key: "km_per_litre", label: t("rp.km_per_litre"), type: "number" },
          { key: "norm", label: t("rp.norm"), type: "number" },
          { key: "low", label: t("rp.low_fills"), type: "number" },
          { key: "per_km", label: t("rp.fuel_per_km"), type: "number", format: money },
          { key: "state", label: t("f.state"), type: "badge", labels: { LOW: t("rp.low"), OK: t("rp.ok") }, tones: { LOW: "danger", OK: "success" } },
        ]}
      />
    </div>
  );
}

/** Transport → Reports → Driver Report: each driver's trips, days, duty hours, km, pay earned, fines and open advance. */
function DriverReport({ initial }) {
  const t = useT("transport");
  const [data, load, busy] = useReport("drivers", initial);
  return (
    <div className={cn("flex flex-col gap-4", busy && "opacity-60")} aria-busy={busy || undefined}>
      <SpanBar data={data} busy={busy} onLoad={load} totals={[[t("rp.pay_total"), money(data.rows.reduce((n, r) => n + r.pay_total, 0))]]} />
      <RecordsGrid
        exportName={`transport-drivers-${data.from}-${data.to}`}
        rows={data.rows.map((r) => ({ ...r, id: r.driver_id }))}
        header={{
          title: t("rp.driver_title", { count: data.rows.length }),
          exportLabel: t("bill.excel"),
          searchLabel: t("bill.filters"),
          pick: { key: "driver_type", label: t("f.driver_type"), all: t("all"), options: ["COMPANY", "RENTAL"].map((v) => ({ value: v, label: t(`opt.driver_type.${v}`) })) },
        }}
        emptyText={t("rp.empty")}
        columns={[
          { key: "driver", label: t("f.driver") },
          { key: "driver_type", label: t("f.driver_type"), type: "badge", labels: { COMPANY: t("opt.driver_type.COMPANY"), RENTAL: t("opt.driver_type.RENTAL") } },
          { key: "phone", label: t("f.phone") },
          { key: "trips", label: t("rp.trips"), type: "number" },
          { key: "duties", label: t("rp.duties"), type: "number" },
          { key: "duty_hours", label: t("rp.duty_hours"), type: "number" },
          { key: "km", label: t("rp.km"), type: "number", grouping: true },
          { key: "night_bill", label: t("rp.night_bill"), type: "number", format: money },
          { key: "holiday_bill", label: t("rp.holiday_bill"), type: "number", format: money },
          { key: "ot_amount", label: t("rp.ot"), type: "number", format: money },
          { key: "pay_total", label: t("rp.pay_total"), type: "number", format: money },
          { key: "fines", label: t("rp.fines"), type: "number" },
          { key: "fine_amount", label: t("rp.fine_amount"), type: "number", format: money },
          { key: "open_advance", label: t("rp.open_advance"), type: "number", format: money },
        ]}
      />
    </div>
  );
}

/** Transport → Reports → Department Usage: requests, people, trips and km by the requester's department. */
function DepartmentUsage({ initial }) {
  const t = useT("transport");
  const [data, load, busy] = useReport("departments", initial);
  return (
    <div className={cn("flex flex-col gap-4", busy && "opacity-60")} aria-busy={busy || undefined}>
      <SpanBar
        data={data}
        busy={busy}
        onLoad={load}
        totals={[
          [t("rp.requests"), num(data.rows.reduce((n, r) => n + r.requests, 0))],
          [t("rp.km"), num(data.rows.reduce((n, r) => n + r.km, 0))],
        ]}
      />
      <RecordsGrid
        exportName={`transport-departments-${data.from}-${data.to}`}
        rows={data.rows.map((r, i) => ({ ...r, id: r.department ?? `none-${i}`, department: r.department ?? t("rp.no_department") }))}
        header={{ title: t("rp.dept_title", { count: data.rows.length }), exportLabel: t("bill.excel"), searchLabel: t("bill.filters") }}
        emptyText={t("rp.empty")}
        columns={[
          { key: "department", label: t("rp.department") },
          { key: "requests", label: t("rp.requests"), type: "number" },
          { key: "completed", label: t("rp.completed"), type: "number" },
          { key: "pending", label: t("rp.pending"), type: "number" },
          { key: "passengers", label: t("rp.passengers"), type: "number" },
          { key: "trips", label: t("rp.trips"), type: "number" },
          { key: "km", label: t("rp.km_share"), type: "number", grouping: true },
        ]}
      />
      <p className="text-xs text-foreground-muted">{t("rp.dept_note")}</p>
    </div>
  );
}

export { CostReport, FuelReport, DriverReport, DepartmentUsage };
