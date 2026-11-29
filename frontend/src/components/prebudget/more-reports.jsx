"use client";

import { useState } from "react";
import { useRouter } from "next/navigation";
import { ChevronLeft, ChevronRight, FileSpreadsheet, Filter, Printer, RotateCcw, Search } from "lucide-react";
import { Button, buttonVariants } from "@/components/ui/button";
import { printDocument } from "@/lib/print-document";
import { useT } from "@/lib/i18n";
import { cn } from "@/lib/utils";
import { usePbPerms } from "./perms";

/*
 * Pre-Budget → Reports (user, 2026-11-29), beside the Budget Report
 * (reports.jsx): Yarn Report, Short / Excess Purchase, Accessories Report,
 * Approval Report, Monthly Summary and the Audit Log (admins only). They
 * share one look — the filter card (Buyer, Budget, From–To and, where
 * budgets are counted, Status: Approved unless others are ticked), the
 * "Counting: …" line, tabs for the views (switched without a reload), a
 * search, Excel (the open view) and Print (A4 landscape).
 */

const n = (v, d = 0) => (v === null || v === undefined || v === "" ? "" : Number(v).toLocaleString("en-US", { minimumFractionDigits: d, maximumFractionDigits: d }));
const day = (s) => {
  if (!s) return "";
  const [y, m, d] = String(s).slice(0, 10).split("-");
  const M = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"][Number(m) - 1];
  return M ? `${d}-${M}-${y}` : s;
};
const when = (iso) => {
  if (!iso) return "";
  const d = new Date(iso);
  const z = new Date(d.getTime() + 6 * 3600 * 1000);
  const h = z.getUTCHours();
  return `${day(z.toISOString())} ${String(h % 12 || 12).padStart(2, "0")}:${String(z.getUTCMinutes()).padStart(2, "0")} ${h < 12 ? "AM" : "PM"}`;
};
const month = (ym) => {
  const [y, m] = String(ym).split("-");
  return `${["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"][Number(m) - 1] ?? m} ${y}`;
};
const field = "h-8 rounded border border-border-strong bg-surface px-2 text-[12px]";
const head = "border border-[#cbd5e1] px-2 py-1.5 font-semibold whitespace-nowrap";
const td = "border border-[#e2e8f0] px-2 py-1";

/** A column: key, its kind (text | qty | money | pct | price | date | when) and an optional own label. */
const fmt = (c, v) => {
  switch (c.kind) {
    case "qty":
      return n(v, c.d ?? 0);
    case "money":
      return n(v, 2);
    case "price":
      return v === null || v === undefined ? "" : n(v, 4);
    case "pct":
      return v === null || v === undefined ? "" : `${n(v, 2)}%`;
    case "date":
      return day(v);
    case "when":
      return when(v);
    case "month":
      return month(v);
    default:
      return v ?? "";
  }
};
const isNum = (c) => ["qty", "money", "pct", "price"].includes(c.kind);

/** The filter card: buyer, budget, from–to and (when `statuses`) the statuses counted. */
function Filters({ screen, data, params, statuses = true, extra = null }) {
  const t = useT("prebudget");
  const router = useRouter();
  const [form, setForm] = useState(() => ({ status: data.statuses ?? ["APPROVED"], from: params.from ?? "", to: params.to ?? "", buyer: params.buyer ?? "", budget_no: params.budget_no ?? "" }));
  const apply = () => {
    const p = new URLSearchParams();
    if (statuses) for (const s of form.status) p.append("status[]", s);
    for (const k of ["from", "to", "buyer", "budget_no"]) if (form[k]) p.set(k, form[k]);
    router.push(`${screen}?${p}`);
  };
  return (
    <section className="rounded-lg border border-border bg-surface p-3 text-[12px]">
      <div className="grid grid-cols-2 gap-2 md:grid-cols-4">
        {["buyer", "budget_no"].map((f) => (
          <label key={f} className="flex flex-col gap-1">
            <span className="text-[11px] font-semibold text-foreground-muted uppercase">{t(`rp.c.${f}`)}</span>
            <select className={field} value={form[f]} onChange={(e) => setForm({ ...form, [f]: e.target.value })}>
              <option value="">{t("rp.all")}</option>
              {(data.options?.[f] ?? []).map((o) => (
                <option key={o} value={o}>
                  {o}
                </option>
              ))}
            </select>
          </label>
        ))}
        {["from", "to"].map((f) => (
          <label key={f} className="flex flex-col gap-1">
            <span className="text-[11px] font-semibold text-foreground-muted uppercase">{t(`rp.${f}`)}</span>
            <input type="date" className={field} value={form[f]} onChange={(e) => setForm({ ...form, [f]: e.target.value })} />
          </label>
        ))}
      </div>
      <div className="mt-3 flex flex-wrap items-center gap-3">
        {statuses ? (
          <>
            <span className="text-[11px] font-semibold text-foreground-muted uppercase">{t("rp.status")}</span>
            {(data.all_statuses ?? []).map((s) => (
              <label key={s} className="inline-flex items-center gap-1.5">
                <input type="checkbox" checked={form.status.includes(s)} onChange={(e) => setForm({ ...form, status: e.target.checked ? [...form.status, s] : form.status.filter((x) => x !== s) })} />
                {t(`budget.status.${s}`)}
              </label>
            ))}
          </>
        ) : null}
        {extra}
        <span className="ml-auto flex gap-2">
          <Button type="button" size="sm" variant="outline" onClick={() => router.push(screen)}>
            <RotateCcw /> {t("rp.reset")}
          </Button>
          <Button type="button" size="sm" onClick={apply}>
            <Filter /> {t("rp.apply")}
          </Button>
        </span>
      </div>
    </section>
  );
}

/** The export address of a report: its own filters (as in the page address) and the open view. */
function exportHref(report, params, view) {
  const p = new URLSearchParams();
  for (const [k, v] of Object.entries(params)) for (const one of [v].flat()) if (one !== undefined && one !== null && one !== "") p.append(k, String(one));
  p.set("report", report);
  if (view) p.set("view", view);
  return `/api/pre-budget/report-export?${p}`;
}

/**
 * A table with the report's look: dark blue head, striped rows, a sticky
 * total line (`total`: column key → value, or a function of the shown rows).
 */
function Table({ cols, rows, total, empty, label }) {
  const t = useT("prebudget");
  return (
    <div className="max-h-[65vh] overflow-auto rounded border border-border">
      <table className="w-full border-collapse text-[11.5px]">
        <thead className="sticky top-0 z-10">
          <tr className="bg-[#1e3a5f] text-white">
            {cols.map((c) => (
              <th key={c.key} className={cn(head, isNum(c) ? "text-right" : "text-left")}>
                {c.label ?? label(c.key)}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.length === 0 ? (
            <tr>
              <td colSpan={cols.length} className="px-3 py-8 text-center text-foreground-muted">
                {empty ?? t("rp.empty")}
              </td>
            </tr>
          ) : (
            rows.map((r, i) => (
              <tr key={i} className="odd:bg-white even:bg-[#f8fafc] hover:bg-brand-subtle">
                {cols.map((c, j) => (
                  <td key={c.key} className={cn(td, isNum(c) ? "text-right tabular-nums whitespace-nowrap" : j === 0 ? "font-semibold" : "", c.kind === "pct" && "bg-[#f5f3ff]", c.wrap && "min-w-64")}>
                    {c.render ? c.render(r) : fmt(c, r[c.key])}
                  </td>
                ))}
              </tr>
            ))
          )}
        </tbody>
        {rows.length && total ? (
          <tfoot className="sticky bottom-0">
            <tr className="bg-[#eef2ff] font-bold">
              {cols.map((c, i) => {
                const v = typeof total === "function" ? total(c.key, rows) : total[c.key];
                return (
                  <td key={c.key} className={cn("border border-[#cbd5e1] px-2 py-1.5", isNum(c) && "text-right tabular-nums whitespace-nowrap")}>
                    {i === 0 ? t("rp.total") : v === undefined ? "" : fmt(c, v)}
                  </td>
                );
              })}
            </tr>
          </tfoot>
        ) : null}
      </table>
    </div>
  );
}

const sumOf = (key, rows) => rows.reduce((a, r) => a + Number(r[key] ?? 0), 0);

/** Prints a table the way it shows: the report's title, its filters, the rows and the totals. */
function printTable({ title, meta, cols, rows, total, label }) {
  printDocument({
    title,
    orientation: "landscape",
    meta,
    sections: [
      {
        columns: cols.map((c) => ({ label: c.label ?? label(c.key), align: isNum(c) ? "right" : "left" })),
        rows: rows.map((r) => cols.map((c) => (c.print ? c.print(r) : fmt(c, r[c.key])))),
        foot: total ? [cols.map((c, i) => (i === 0 ? { v: "Total", bold: true } : (typeof total === "function" ? total(c.key, rows) : total[c.key]) === undefined ? "" : { v: fmt(c, typeof total === "function" ? total(c.key, rows) : total[c.key]), bold: true }))] : undefined,
        dense: true,
      },
    ],
  });
}

/** The tabs and tools row: views, search, Excel, Print. */
function Toolbar({ views, view, setView, counts, find, setFind, excel, onPrint, extra }) {
  const t = useT("prebudget");
  // Excel takes prebudget.export, Print prebudget.print (user, 2026-11-29).
  const perms = usePbPerms();
  if (!perms.export) excel = null;
  if (!perms.print) onPrint = null;
  return (
    <div className="mb-2 flex flex-wrap items-center gap-2">
      {views.map(([v, label]) => (
        <button key={v} type="button" onClick={() => setView(v)} className={cn("rounded-full border px-3 py-1 text-[12px] font-semibold", view === v ? "border-brand bg-brand text-brand-foreground" : "border-border hover:bg-surface-muted")}>
          {label} {counts?.[v] !== undefined ? <span className={view === v ? "opacity-80" : "text-foreground-muted"}>{counts[v]}</span> : null}
        </button>
      ))}
      <span className="ml-auto flex flex-wrap items-center gap-2">
        {extra}
        {setFind ? (
          <span className="relative">
            <Search className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-foreground-subtle" />
            <input value={find} onChange={(e) => setFind(e.target.value)} placeholder={t("rp.search")} aria-label={t("rp.search")} className={cn(field, "w-56 pl-8")} />
          </span>
        ) : null}
        {excel ? (
          <a href={excel} className={buttonVariants({ size: "sm", variant: "outline" })}>
            <FileSpreadsheet /> {t("rp.excel")}
          </a>
        ) : null}
        {onPrint ? (
          <Button type="button" size="sm" onClick={onPrint}>
            <Printer /> {t("rp.print")}
          </Button>
        ) : null}
      </span>
    </div>
  );
}

const counting = (t, statuses) => t("rp.counting", { statuses: (statuses ?? []).map((s) => t(`budget.status.${s}`)).join(", ") });
const metaOf = (t, data, params) => [
  ...(data.statuses ? [[t("rp.status"), data.statuses.map((s) => t(`budget.status.${s}`)).join(", ")]] : []),
  ...(params.from || params.to ? [[`${t("rp.from")} – ${t("rp.to")}`, `${day(params.from) || "…"} – ${day(params.to) || "…"}`]] : []),
  ...["buyer", "budget_no"].filter((k) => params[k]).map((k) => [t(`rp.c.${k}`), params[k]]),
];
const matches = (needle, r, keys) => !needle || keys.some((k) => String(r[k] ?? "").toLowerCase().includes(needle));

/* ── Yarn Report ───────────────────────────────────────────────────── */

const YARN_FIGS = [
  { key: "required", kind: "qty" }, { key: "from_stock", kind: "qty" }, { key: "need", kind: "qty" }, { key: "purchase", kind: "qty" },
  { key: "diff", kind: "qty" }, { key: "diff_pct", kind: "pct" }, { key: "avg_price", kind: "price" }, { key: "stock_value", kind: "money" },
  { key: "main_value", kind: "money" }, { key: "pi_value", kind: "money" }, { key: "excess_value", kind: "money" }, { key: "short_value", kind: "money" }, { key: "pi_total", kind: "money" },
];

function YarnReportView({ data, params }) {
  const t = useT("prebudget");
  const [view, setView] = useState("yarn_count");
  const [find, setFind] = useState("");
  const label = (k) => t(`rp.c.${k}`);
  const cols = [{ key: view, kind: "text" }, { key: "budgets", kind: "qty" }, { key: "styles", kind: "qty" }, ...YARN_FIGS];
  const rows = (data.views[view] ?? []).filter((r) => matches(find.trim().toLowerCase(), r, [view]));
  const total = (k, rs) => (k === "diff_pct" ? (sumOf("required", rs) > 0 ? (sumOf("diff", rs) / sumOf("required", rs)) * 100 : null) : k === "avg_price" ? (sumOf("purchase", rs) > 0 ? sumOf("pi_value", rs) / sumOf("purchase", rs) : null) : k === "budgets" || k === "styles" || k === view ? undefined : sumOf(k, rs));
  const views = Object.keys(data.views).map((v) => [v, t(`rp.yview.${v}`)]);
  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <Filters screen="/pre-budget/yarn-report" data={data} params={params} />
      <section className="rounded-lg border border-border bg-surface p-3">
        <Toolbar views={views} view={view} setView={setView} counts={Object.fromEntries(views.map(([v]) => [v, data.views[v].length]))} find={find} setFind={setFind} excel={exportHref("yarn", params, view)}
          onPrint={() => printTable({ title: `${t("rp.yarn_title")} — ${t(`rp.yview.${view}`)}`, meta: metaOf(t, data, params), cols, rows, total, label })} />
        <p className="mb-2 font-bold">{counting(t, data.statuses)}</p>
        <Table cols={cols} rows={rows} total={total} label={label} />
      </section>
    </div>
  );
}

/* ── Short / Excess Purchase ───────────────────────────────────────── */

function PurchaseReportView({ data, params, kind }) {
  const t = useT("prebudget");
  const [find, setFind] = useState("");
  const label = (k) => t(`rp.c.${k}`);
  const cols = [
    { key: "budget_no", kind: "text" }, { key: "buyer", kind: "text" }, { key: "styles", kind: "text", wrap: true },
    { key: "status", kind: "text", render: (r) => t(`budget.status.${r.status}`), print: (r) => t(`budget.status.${r.status}`) },
    { key: "type", kind: "text", render: (r) => t(`budget.section.${r.type}`), print: (r) => t(`budget.section.${r.type}`) },
    { key: "yarn_count", kind: "text" }, { key: "composition", kind: "text" }, { key: "fabric_type", kind: "text" }, { key: "unit", kind: "text" },
    { key: "need", kind: "qty", d: 0 }, { key: "purchase", kind: "qty", d: 0 }, { key: "qty", kind: "qty", d: 0, label: t(kind === "short" ? "rp.c.qty" : "rp.c.qty") },
    ...(kind === "short" ? [{ key: "action", kind: "text", render: (r) => (r.action ? t(`rp.action.${r.action}`) : <span className="text-warning">{t("rp.not_set")}</span>), print: (r) => (r.action ? t(`rp.action.${r.action}`) : t("rp.not_set")) }] : []),
    { key: "price", kind: "money" }, { key: "value", kind: "money" }, { key: "updated_at", kind: "when" }, { key: "by", kind: "text" },
  ];
  const rows = data.rows.filter((r) => matches(find.trim().toLowerCase(), r, ["budget_no", "buyer", "styles", "yarn_count", "composition", "fabric_type"]));
  const total = (k, rs) => (k === "value" ? sumOf("value", rs) : undefined);
  const screen = kind === "short" ? "/pre-budget/short-purchase" : "/pre-budget/excess-purchase";
  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <Filters screen={screen} data={data} params={params} />
      <section className="rounded-lg border border-border bg-surface p-3">
        <Toolbar views={[]} find={find} setFind={setFind} excel={exportHref(kind, params)}
          onPrint={() => printTable({ title: t(`rp.${kind}_title`), meta: metaOf(t, data, params), cols, rows, total, label })}
          extra={<span className="font-semibold">{n(data.totals.qty_kg)} kg{data.totals.qty_yds ? ` · ${n(data.totals.qty_yds)} yds` : ""} · ${n(data.totals.value, 2)}</span>} />
        <p className="mb-2">
          <b>{counting(t, data.statuses)}</b>
          {kind === "short" ? <span className="text-foreground-muted"> · {t("rp.shortage_note")}</span> : null}
        </p>
        <Table cols={cols} rows={rows} total={total} label={label} />
      </section>
    </div>
  );
}

/* ── Accessories Report ────────────────────────────────────────────── */

function AccessoriesReportView({ data, params }) {
  const t = useT("prebudget");
  const [view, setView] = useState("style");
  const [find, setFind] = useState("");
  const label = (k) => t(`rp.c.${k}`);
  const needle = find.trim().toLowerCase();
  const views = [...Object.keys(data.views), "matrix"].map((v) => [v, t(`rp.aview.${v}`)]);
  let cols;
  let rows;
  if (view === "matrix") {
    cols = [{ key: "style", kind: "text" }, { key: "budget_no", kind: "text" }, ...data.matrix.items.map((i) => ({ key: `i:${i}`, kind: "money", label: i })), { key: "value", kind: "money" }];
    rows = data.matrix.rows.filter((r) => matches(needle, r, ["style", "budget_no"])).map((r) => ({ ...r, ...Object.fromEntries(Object.entries(r.cells).map(([k, v]) => [`i:${k}`, v])) }));
  } else {
    const lead = { style: ["style", "budget_no", "buyer", "items", "suppliers"], item: ["item", "styles", "suppliers"], supplier: ["supplier", "items", "styles"], buyer: ["buyer", "styles", "items"] }[view];
    const figs = { style: ["order_qty", "style_value", "value", "cost_pc", "acc_pct"], buyer: ["order_qty", "style_value", "value", "acc_pct"] }[view] ?? ["value"];
    cols = [...lead.map((k) => ({ key: k, kind: ["items", "suppliers", "styles"].includes(k) ? "qty" : "text" })), ...figs.map((k) => ({ key: k, kind: k === "acc_pct" ? "pct" : k === "cost_pc" ? "price" : k === "order_qty" ? "qty" : "money" }))];
    rows = (data.views[view] ?? []).filter((r) => matches(needle, r, lead));
  }
  const total = (k, rs) => (k === "acc_pct" ? (sumOf("style_value", rs) > 0 ? (sumOf("value", rs) / sumOf("style_value", rs)) * 100 : null) : k === "cost_pc" ? (sumOf("order_qty", rs) > 0 ? sumOf("value", rs) / sumOf("order_qty", rs) : null) : ["value", "order_qty", "style_value"].includes(k) || k.startsWith("i:") ? sumOf(k, rs) : undefined);
  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <Filters screen="/pre-budget/accessories-report" data={data} params={params} />
      <section className="rounded-lg border border-border bg-surface p-3">
        <Toolbar views={views} view={view} setView={setView} counts={Object.fromEntries(views.map(([v]) => [v, v === "matrix" ? data.matrix.rows.length : data.views[v].length]))} find={find} setFind={setFind} excel={exportHref("accessories", params, view)}
          onPrint={() => printTable({ title: `${t("rp.acc_title")} — ${t(`rp.aview.${view}`)}`, meta: metaOf(t, data, params), cols, rows, total, label })} />
        <p className="mb-2 font-bold">{counting(t, data.statuses)}</p>
        <Table cols={cols} rows={rows} total={total} label={label} />
      </section>
    </div>
  );
}

/* ── Approval Report ───────────────────────────────────────────────── */

function Kpis({ items }) {
  return (
    <div className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
      {items.map(([label, value, tone], i) => (
        <div key={i} className="rounded-lg border border-border bg-surface px-3 py-2.5">
          <div className="text-[11px] font-semibold tracking-wide text-foreground-muted uppercase">{label}</div>
          <div className={cn("mt-1 text-xl font-bold tabular-nums", tone)}>{value}</div>
        </div>
      ))}
    </div>
  );
}

function ApprovalReportView({ data, params }) {
  const t = useT("prebudget");
  const [view, setView] = useState("rounds");
  const [find, setFind] = useState("");
  const label = (k) => t(`rp.c.${k}`);
  const s = data.summary;
  const tone = { APPROVED: "bg-success-subtle text-success", PENDING: "bg-warning-subtle text-warning", RETURNED: "bg-danger-subtle text-danger", REJECTED: "bg-danger-subtle text-danger" };
  const status = (r) => <span className={cn("rounded px-2 py-0.5 text-[11px] font-semibold", tone[r.status] ?? "bg-surface-muted")}>{t(`rp.astatus.${r.status}`)}</span>;
  const tables = {
    rounds: {
      cols: [
        { key: "budget_no", kind: "text" }, { key: "buyer", kind: "text" }, { key: "fob_value", kind: "money" }, { key: "sent_at", kind: "when" }, { key: "sent_by", kind: "text" },
        { key: "status", kind: "text", render: status, print: (r) => t(`rp.astatus.${r.status}`) }, { key: "at_step", kind: "text" },
        ...data.steps.map((st, i) => ({ key: `step${i}`, kind: "text", label: st, render: (r) => (r.steps[i] ? <span>{r.steps[i].by}<br /><span className="text-foreground-muted">{when(r.steps[i].at)}</span></span> : ""), print: (r) => (r.steps[i] ? `${r.steps[i].by ?? ""} ${when(r.steps[i].at)}` : "") })),
        { key: "returns", kind: "qty" }, { key: "days", kind: "qty", d: 1 },
      ],
      rows: data.rows.filter((r) => matches(find.trim().toLowerCase(), r, ["budget_no", "buyer", "sent_by"])),
      total: (k, rs) => (k === "fob_value" || k === "returns" ? sumOf(k, rs) : undefined),
    },
    signers: { cols: [{ key: "approver", kind: "text" }, { key: "approved", kind: "qty" }, { key: "returned", kind: "qty" }, { key: "rejected", kind: "qty" }, { key: "avg_hours", kind: "qty", d: 1 }], rows: data.approvers, total: null },
    months: { cols: [{ key: "month", kind: "month" }, { key: "sent", kind: "qty" }, { key: "approved", kind: "qty" }, { key: "returned", kind: "qty" }], rows: data.months, total: (k, rs) => (k === "month" ? undefined : sumOf(k, rs)) },
  };
  const cur = tables[view];
  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <Filters screen="/pre-budget/approval-report" data={data} params={params} statuses={false} />
      <Kpis items={[[t("rp.kpi_sent"), n(s.sent)], [t("rp.c.approved"), n(s.approved), "text-success"], [t("rp.c.pending"), n(s.pending), "text-warning"], [t("rp.c.returned"), n(s.returned), "text-danger"], [t("rp.c.returns"), n(s.returns)], [t("rp.kpi_avg_days"), s.avg_days === null ? "—" : n(s.avg_days, 1)]]} />
      <section className="rounded-lg border border-border bg-surface p-3">
        <Toolbar views={[["rounds", t("rp.rounds")], ["signers", t("rp.signers")], ["months", t("rp.months")]]} view={view} setView={setView} counts={{ rounds: data.rows.length, signers: data.approvers.length, months: data.months.length }}
          find={view === "rounds" ? find : undefined} setFind={view === "rounds" ? setFind : undefined} excel={exportHref("approval", params)}
          onPrint={() => printTable({ title: `${t("rp.approval_title")} — ${t(`rp.${view}`)}`, meta: metaOf(t, data, params), cols: cur.cols, rows: cur.rows, total: cur.total, label })} />
        <Table cols={cur.cols} rows={cur.rows} total={cur.total} label={label} />
      </section>
    </div>
  );
}

/* ── Monthly Summary ───────────────────────────────────────────────── */

const MONTH_FIGS = [
  { key: "budgets", kind: "qty" }, { key: "order_qty", kind: "qty" }, { key: "fob_value", kind: "money" }, { key: "total_cost", kind: "money" },
  { key: "cm", kind: "money" }, { key: "cm_pct", kind: "pct" }, { key: "utilities", kind: "money" }, { key: "utilities_pct", kind: "pct" }, { key: "cm_utilities", kind: "money" }, { key: "cm_utilities_pct", kind: "pct" },
];

function MonthlySummaryView({ data }) {
  const t = useT("prebudget");
  const router = useRouter();
  const [view, setView] = useState("month");
  const label = (k) => t(`rp.c.${k}`);
  const cols = [{ key: view, kind: view === "month" ? "month" : "text" }, ...MONTH_FIGS];
  const rows = view === "month" ? data.months : data.buyers;
  const total = (k) => (k === "month" || k === "buyer" ? undefined : data.totals[k]);
  const max = Math.max(1, ...data.months.map((m) => m.fob_value));
  const T = data.totals;
  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <section className="flex flex-wrap items-center gap-3 rounded-lg border border-border bg-surface p-3">
        <span className="text-[11px] font-semibold text-foreground-muted uppercase">{t("rp.year")}</span>
        <select className={field} value={data.year} onChange={(e) => router.push(`/pre-budget/monthly-summary?year=${e.target.value}`)}>
          {data.years.map((y) => (
            <option key={y} value={y}>
              {y}
            </option>
          ))}
        </select>
        <b className="ml-2">{counting(t, ["APPROVED"])}</b>
      </section>
      <Kpis
        items={[
          [t("rp.c.budgets"), n(T.budgets)],
          [t("rp.c.fob_value"), `$${n(T.fob_value, 0)}`],
          [t("rp.c.total_cost"), `$${n(T.total_cost, 0)}`],
          [t("rp.c.cm_utilities_pct"), T.cm_utilities_pct === null ? "—" : `${n(T.cm_utilities_pct, 2)}%`, "text-brand"],
          [t("rp.pending_card"), `${n(data.pending.budgets)} · $${n(data.pending.fob_value, 0)}`, "text-warning"],
          [t("rp.drafts_card"), n(data.drafts)],
        ]}
      />
      <section className="rounded-lg border border-border bg-surface p-3">
        <p className="mb-2 text-[13px] font-semibold">{t("rp.c.fob_value")} · {data.year}</p>
        <div className="flex h-40 items-end gap-2">
          {data.months.map((m) => (
            <div key={m.month} className="flex flex-1 flex-col items-center gap-1" title={`${month(m.month)}: $${n(m.fob_value, 2)}`}>
              <span className="text-[10px] text-foreground-muted tabular-nums">{m.fob_value ? `${n(m.fob_value / 1000, 0)}k` : ""}</span>
              <div className="w-full rounded-t bg-brand/80" style={{ height: `${(m.fob_value / max) * 120}px`, minHeight: m.fob_value ? 3 : 0 }} />
              <span className="text-[10px] text-foreground-muted">{month(m.month).slice(0, 3)}</span>
            </div>
          ))}
        </div>
      </section>
      <section className="rounded-lg border border-border bg-surface p-3">
        <Toolbar views={[["month", t("rp.by_month")], ["buyer", t("rp.by_buyer")]]} view={view} setView={setView} counts={{ month: data.months.filter((m) => m.budgets).length, buyer: data.buyers.length }}
          excel={exportHref("monthly", { year: data.year }, view)}
          onPrint={() => printTable({ title: `${t("rp.monthly_title")} — ${data.year}`, meta: [[t("rp.status"), t("budget.status.APPROVED")]], cols, rows, total, label })} />
        <Table cols={cols} rows={rows} total={total} label={label} />
      </section>
    </div>
  );
}

/* ── Audit Log (admins only) ───────────────────────────────────────── */

function AuditLogView({ data, params }) {
  const t = useT("prebudget");
  const perms = usePbPerms();
  const router = useRouter();
  const [form, setForm] = useState({ subject: params.subject ?? "", kind: params.kind ?? "", user: params.user ?? "", from: params.from ?? "", to: params.to ?? "" });
  const go = (page) => {
    const p = new URLSearchParams();
    for (const [k, v] of Object.entries(form)) if (v) p.set(k, v);
    if (page > 1) p.set("page", String(page));
    router.push(`/pre-budget/audit-log?${p}`);
  };
  const m = data.meta;
  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <section className="flex flex-wrap items-end gap-2 rounded-lg border border-border bg-surface p-3">
        <select className={field} value={form.subject} onChange={(e) => setForm({ ...form, subject: e.target.value })} aria-label={t("rp.c.subject")}>
          <option value="">{t("rp.all_subjects")}</option>
          {["BUDGET", "REQUISITION"].map((s) => (
            <option key={s} value={s}>
              {t(`rp.subject.${s}`)}
            </option>
          ))}
        </select>
        <select className={field} value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value })} aria-label={t("rp.c.kind")}>
          <option value="">{t("rp.all_kinds")}</option>
          {data.kinds.map((k) => (
            <option key={k} value={k}>
              {k}
            </option>
          ))}
        </select>
        <select className={field} value={form.user} onChange={(e) => setForm({ ...form, user: e.target.value })} aria-label={t("rp.c.user")}>
          <option value="">{t("rp.all_users")}</option>
          {data.users.map((u) => (
            <option key={u} value={u}>
              {u}
            </option>
          ))}
        </select>
        <input type="date" className={field} value={form.from} onChange={(e) => setForm({ ...form, from: e.target.value })} aria-label={t("rp.from")} />
        <input type="date" className={field} value={form.to} onChange={(e) => setForm({ ...form, to: e.target.value })} aria-label={t("rp.to")} />
        <Button type="button" size="sm" onClick={() => go(1)}>
          <Filter /> {t("rp.apply")}
        </Button>
        <Button type="button" size="sm" variant="outline" onClick={() => router.push("/pre-budget/audit-log")}>
          <RotateCcw /> {t("rp.reset")}
        </Button>
        {perms.export ? (
          <a href={exportHref("audit", params)} className={cn(buttonVariants({ size: "sm", variant: "outline" }), "ml-auto")}>
            <FileSpreadsheet /> {t("rp.excel")}
          </a>
        ) : null}
      </section>
      <section className="rounded-lg border border-border bg-surface p-3">
        <div className="max-h-[68vh] overflow-auto rounded border border-border">
          <table className="w-full border-collapse text-[11.5px]">
            <thead className="sticky top-0 z-10">
              <tr className="bg-[#1e3a5f] text-white">
                {["sl", "at", "subject", "kind", "ref", "summary", "user"].map((k) => (
                  <th key={k} className={cn(head, "text-left")}>
                    {k === "sl" ? t("rp.c.sl") : t(`rp.c.${k}`)}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {data.rows.length === 0 ? (
                <tr>
                  <td colSpan={7} className="px-3 py-8 text-center text-foreground-muted">
                    {t("rp.empty")}
                  </td>
                </tr>
              ) : (
                data.rows.map((r, i) => (
                  <tr key={r.batch} className="align-top odd:bg-white even:bg-[#f8fafc]">
                    <td className={cn(td, "text-center tabular-nums")}>{(m.page - 1) * m.per_page + i + 1}</td>
                    <td className={cn(td, "whitespace-nowrap")}>{when(r.at)}</td>
                    <td className={td}>{t(`rp.subject.${r.subject}`)}</td>
                    <td className={cn(td, "font-semibold")}>{r.kind}</td>
                    <td className={cn(td, "font-mono whitespace-nowrap")}>
                      {r.ref}
                      {r.records > 1 ? <div className="text-[10.5px] text-foreground-muted">{t("rp.records", { n: r.records })}</div> : null}
                    </td>
                    <td className={cn(td, "min-w-80")}>
                      {r.changes.map((c, j) => (
                        <div key={j}>
                          <b>{c.column}</b>: {c.old !== null && c.old !== undefined ? <><span className="text-danger line-through">{c.old}</span> → </> : null}<span className="text-success">{c.new ?? "—"}</span>
                        </div>
                      ))}
                      {r.more ? <div className="text-foreground-muted">{t("rp.more", { n: r.more })}</div> : null}
                    </td>
                    <td className={td}>{r.user}</td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
        {m.last_page > 1 ? (
          <div className="mt-2 flex items-center justify-end gap-2">
            <Button size="sm" variant="outline" disabled={m.page <= 1} onClick={() => go(m.page - 1)} aria-label={t("rp.prev")}>
              <ChevronLeft />
            </Button>
            <span className="text-foreground-muted tabular-nums">{t("rp.page", { page: m.page, last: m.last_page })}</span>
            <Button size="sm" variant="outline" disabled={m.page >= m.last_page} onClick={() => go(m.page + 1)} aria-label={t("rp.next")}>
              <ChevronRight />
            </Button>
          </div>
        ) : null}
      </section>
    </div>
  );
}

export { YarnReportView, PurchaseReportView, AccessoriesReportView, ApprovalReportView, MonthlySummaryView, AuditLogView };
