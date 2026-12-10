"use client";

import { useMemo, useState } from "react";
import { useRouter } from "next/navigation";
import { FileSpreadsheet, Filter, Printer, RotateCcw, Search } from "lucide-react";
import { Button, buttonVariants } from "@/components/ui/button";
import { printDocument } from "@/lib/print-document";
import { useT } from "@/lib/i18n";
import { cn } from "@/lib/utils";
import { usePbPerms } from "./perms";

/*
 * Pre-Budget → Reports → Budget Report (user, 2026-11-29): the counted
 * budgets' quantities and costs by Factory, Budget, Style, Job No and Item.
 * Approved budgets unless other statuses are ticked — the line above the
 * table always says which. The filters live in the address (a filtered
 * report can be bookmarked); the five views come together, so the tabs
 * switch at once. "Cost breakdown" shows or hides the cost columns; Excel
 * downloads the open view, Print gives it on A4 landscape.
 */

const SCREEN = "/pre-budget/budget-report";
const FILTERS = ["buyer", "factory", "item", "style", "job_no", "budget_no"];
const QTY = new Set(["order_qty", "required", "from_stock", "purchase", "excess"]);
const COSTS = ["knitting", "dyeing", "yarn_dyeing", "aop", "accessories", "embellishment", "badge"];
// CM, All Utilities and the two together, each with its share of the Net FOB (user, 2026-11-29).
const PCT = { cm_pct: "cm", utilities_pct: "utilities", cm_utilities_pct: "cm_utilities" };
const pct = (v) => (v === null || v === undefined || v === "" ? "" : `${n(v, 2)}%`);
const LEAD = {
  factory: ["factory", "buyer", "budgets", "styles"],
  budget: ["budget_no", "buyer", "style", "date", "shipment", "status"],
  style: ["style", "buyer", "budget_no", "job_no"],
  job: ["job_no", "buyer", "style"],
  item: ["item", "buyer", "budgets", "styles"],
};
const n = (v, d = 0) => (v === null || v === undefined || v === "" ? "" : Number(v).toLocaleString("en-US", { minimumFractionDigits: d, maximumFractionDigits: d }));
const day = (s) => {
  if (!s) return "";
  const [y, m, d] = String(s).slice(0, 10).split("-");
  const M = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"][Number(m) - 1];
  return M ? `${d}-${M}-${y}` : s;
};

function BudgetReportView({ data, params }) {
  const t = useT("prebudget");
  const perms = usePbPerms();
  const router = useRouter();
  const [view, setView] = useState("budget");
  const [costs, setCosts] = useState(true);
  const [find, setFind] = useState("");
  const [form, setForm] = useState(() => ({
    status: data.statuses,
    from: params.from ?? "",
    to: params.to ?? "",
    ...Object.fromEntries(FILTERS.map((f) => [f, params[f] ?? ""])),
  }));

  const figures = useMemo(() => {
    const all = ["order_qty", "fob_value", "net_fob", "required", "from_stock", "purchase", "excess", "yarn_value", "excess_value", "woven_value", ...COSTS, "total_cost", "cm", "cm_pct", "utilities", "utilities_pct", "cm_utilities", "cm_utilities_pct"];
    const discounted = Math.abs((data.totals.net_fob ?? 0) - (data.totals.fob_value ?? 0)) > 0.005;
    return all.filter((f) => (f !== "woven_value" || data.totals.woven_value > 0) && (f !== "net_fob" || discounted) && (costs || !COSTS.includes(f)));
  }, [data.totals, costs]);
  const cols = [...LEAD[view], ...figures];
  const needle = find.trim().toLowerCase();
  const rows = (data.views[view] ?? []).filter((r) => !needle || LEAD[view].some((k) => String(r[k] ?? "").toLowerCase().includes(needle)));
  const sum = (f) => rows.reduce((a, r) => a + Number(r[f] ?? 0), 0);
  // A share is worked out again from the shown rows' sums, never added up.
  const total = (f) => (PCT[f] ? (sum("net_fob") > 0 ? (sum(PCT[f]) / sum("net_fob")) * 100 : null) : sum(f));
  const fig = (f, v) => (PCT[f] ? pct(v) : n(v, QTY.has(f) ? 0 : 2));
  const label = (c) => t(`rp.c.${c}`);
  const cell = (r, c) => (c === "date" ? day(r.date) : c === "shipment" ? (r.shipment ?? "").split(", ").map(day).join(", ") : c === "status" ? (r.status ?? "").split(", ").map((s) => t(`budget.status.${s}`)).join(", ") : c === "budgets" || c === "styles" ? n(r[c]) : (r[c] ?? ""));
  const counting = t("rp.counting", { statuses: data.statuses.map((s) => t(`budget.status.${s}`)).join(", ") });

  const query = () => {
    const p = new URLSearchParams();
    for (const s of form.status) p.append("status[]", s);
    for (const k of ["from", "to", ...FILTERS]) if (form[k]) p.set(k, form[k]);
    return p;
  };
  const apply = () => router.push(`${SCREEN}?${query()}`);
  const exportHref = () => {
    const p = query();
    p.set("report", "budget");
    p.set("view", view);
    return `/api/pre-budget/report-export?${p}`;
  };
  const print = () =>
    printDocument({
      title: `${t("rp.budget_title")} — ${t(`rp.view.${view}`)}`,
      orientation: "landscape",
      meta: [[t("rp.status"), data.statuses.map((s) => t(`budget.status.${s}`)).join(", ")], ...(form.from || form.to ? [[`${t("rp.from")} – ${t("rp.to")}`, `${day(form.from) || "…"} – ${day(form.to) || "…"}`]] : []), ...FILTERS.filter((f) => form[f]).map((f) => [label(f), form[f]])],
      sections: [
        {
          columns: cols.map((c) => ({ label: label(c), align: figures.includes(c) ? "right" : "left", nowrap: ["date", "budget_no", "job_no"].includes(c) })),
          rows: rows.map((r) => cols.map((c) => (figures.includes(c) ? fig(c, r[c]) : cell(r, c)))),
          foot: [cols.map((c, i) => (i === 0 ? { v: t("rp.total"), bold: true } : figures.includes(c) ? { v: fig(c, total(c)), bold: true } : ""))],
          empty: t("rp.empty"),
          dense: true,
        },
      ],
    });

  const field = "h-8 rounded border border-border-strong bg-surface px-2 text-[12px]";
  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <section className="rounded-lg border border-border bg-surface p-3">
        <div className="grid grid-cols-2 gap-2 md:grid-cols-4 xl:grid-cols-8">
          {FILTERS.map((f) => (
            <label key={f} className="flex flex-col gap-1">
              <span className="text-[11px] font-semibold text-foreground-muted uppercase">{label(f)}</span>
              <select className={field} value={form[f]} onChange={(e) => setForm({ ...form, [f]: e.target.value })}>
                <option value="">{t("rp.all")}</option>
                {(data.options[f] ?? []).map((o) => (
                  <option key={o} value={o}>
                    {o}
                  </option>
                ))}
              </select>
            </label>
          ))}
          <label className="flex flex-col gap-1">
            <span className="text-[11px] font-semibold text-foreground-muted uppercase">{t("rp.from")}</span>
            <input type="date" className={field} value={form.from} onChange={(e) => setForm({ ...form, from: e.target.value })} />
          </label>
          <label className="flex flex-col gap-1">
            <span className="text-[11px] font-semibold text-foreground-muted uppercase">{t("rp.to")}</span>
            <input type="date" className={field} value={form.to} onChange={(e) => setForm({ ...form, to: e.target.value })} />
          </label>
        </div>
        <div className="mt-3 flex flex-wrap items-center gap-3">
          <span className="text-[11px] font-semibold text-foreground-muted uppercase">{t("rp.status")}</span>
          {data.all_statuses.map((s) => (
            <label key={s} className="inline-flex items-center gap-1.5">
              <input type="checkbox" checked={form.status.includes(s)} onChange={(e) => setForm({ ...form, status: e.target.checked ? [...form.status, s] : form.status.filter((x) => x !== s) })} />
              {t(`budget.status.${s}`)}
            </label>
          ))}
          <span className="ml-auto flex gap-2">
            <Button type="button" size="sm" variant="outline" onClick={() => router.push(SCREEN)}>
              <RotateCcw /> {t("rp.reset")}
            </Button>
            <Button type="button" size="sm" onClick={apply}>
              <Filter /> {t("rp.apply")}
            </Button>
          </span>
        </div>
      </section>

      <section className="rounded-lg border border-border bg-surface p-3">
        <div className="mb-2 flex flex-wrap items-center gap-2">
          {Object.keys(LEAD).map((v) => (
            <button key={v} type="button" onClick={() => setView(v)} className={cn("rounded-full border px-3 py-1 text-[12px] font-semibold", view === v ? "border-brand bg-brand text-brand-foreground" : "border-border hover:bg-surface-muted")}>
              {t(`rp.view.${v}`)} <span className={view === v ? "opacity-80" : "text-foreground-muted"}>{(data.views[v] ?? []).length}</span>
            </button>
          ))}
          <span className="ml-auto flex flex-wrap items-center gap-2">
            <label className="inline-flex items-center gap-1.5">
              <input type="checkbox" checked={costs} onChange={(e) => setCosts(e.target.checked)} /> {t("rp.costs")}
            </label>
            <span className="relative">
              <Search className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-foreground-subtle" />
              <input value={find} onChange={(e) => setFind(e.target.value)} placeholder={t("rp.search")} aria-label={t("rp.search")} className={cn(field, "w-56 pl-8")} />
            </span>
            {perms.export ? (
              <a href={exportHref()} className={buttonVariants({ size: "sm", variant: "outline" })}>
                <FileSpreadsheet /> {t("rp.excel")}
              </a>
            ) : null}
            {perms.print ? (
              <Button type="button" size="sm" onClick={print}>
                <Printer /> {t("rp.print")}
              </Button>
            ) : null}
          </span>
        </div>
        <p className="mb-2 text-foreground-muted">
          <b className="text-foreground">{counting}</b> · {t("rp.date_hint")}
        </p>
        <div className="max-h-[65vh] overflow-auto rounded border border-border">
          <table className="w-full border-collapse text-[11.5px]">
            <thead className="sticky top-0 z-10">
              <tr className="bg-[#1e3a5f] text-white">
                {cols.map((c) => (
                  <th key={c} className={cn("border border-[#cbd5e1] px-2 py-1.5 font-semibold whitespace-nowrap", figures.includes(c) ? "text-right" : "text-left")}>
                    {label(c)}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {rows.length === 0 ? (
                <tr>
                  <td colSpan={cols.length} className="px-3 py-8 text-center text-foreground-muted">
                    {t("rp.empty")}
                  </td>
                </tr>
              ) : (
                rows.map((r, i) => (
                  <tr key={i} className="odd:bg-white even:bg-[#f8fafc] hover:bg-brand-subtle">
                    {cols.map((c, j) => (
                      <td key={c} className={cn("border border-[#e2e8f0] px-2 py-1", figures.includes(c) ? "text-right tabular-nums whitespace-nowrap" : j === 0 ? "font-semibold" : "", (c === "total_cost" || c === "cm_utilities_pct") && "font-semibold", PCT[c] && "bg-[#f5f3ff]")}>
                        {figures.includes(c) ? fig(c, r[c]) : cell(r, c)}
                      </td>
                    ))}
                  </tr>
                ))
              )}
            </tbody>
            {rows.length ? (
              <tfoot className="sticky bottom-0">
                <tr className="bg-[#eef2ff] font-bold">
                  {cols.map((c, i) => (
                    <td key={c} className={cn("border border-[#cbd5e1] px-2 py-1.5", figures.includes(c) && "text-right tabular-nums whitespace-nowrap")}>
                      {i === 0 ? t("rp.total") : figures.includes(c) ? fig(c, total(c)) : ""}
                    </td>
                  ))}
                </tr>
              </tfoot>
            ) : null}
          </table>
        </div>
      </section>
    </div>
  );
}

export { BudgetReportView };
