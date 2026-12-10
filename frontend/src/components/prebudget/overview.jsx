"use client";

import { useState } from "react";
import Link from "next/link";
import { ArrowLeft, Eye, FileSpreadsheet, Pencil, Printer, Search } from "lucide-react";
import { Button, buttonVariants } from "@/components/ui/button";
import { printDocument } from "@/lib/print-document";
import { useT } from "@/lib/i18n";
import { usePbPerms } from "./perms";
import { ReorderBadge } from "./reorder-badge";

/*
 * Pre-Budget → Budget Overview (user, 2026-11-22): every budget's orders at a
 * glance — "Order Overview of Buyer - Brand - Season - Factory" at the top
 * centre, then one line per style (its requisitions together: every colour
 * and size it has, the quantities and values added up): SL, Buyer, Brand, Dept, Style, Job
 * No, Item, Artwork, Fabrication, Order Color, Size Range, Order Qty, FOB
 * Price, FOB Value, PO-wise RFI/SD Date, with the totals. The budgets are
 * listed first (OverviewList) and one opens with a click (or from a budget's
 * Overview button, ?budget=PB-…); Print gives the same
 * on A4 landscape; Excel downloads the same as a book, the artwork in it.
 */

const SCREEN = "/pre-budget/budget-overview";
const n = (v, d = 0) => (v === null || v === undefined || v === "" ? "" : Number(v).toLocaleString("en-US", { minimumFractionDigits: d, maximumFractionDigits: d }));
const money = (v) => (v === null || v === undefined || v === "" ? "" : `$${n(v, 2)}`);
const day = (s) => {
  if (!s) return "";
  const d = new Date(`${String(s).slice(0, 10)}T00:00:00`);
  return Number.isNaN(d.getTime()) ? s : d.toLocaleDateString("en-GB", { day: "2-digit", month: "short", year: "numeric" }).replace(/ /g, "-");
};

const th = "border border-[#cbd5e1] px-2 py-1.5 font-semibold whitespace-nowrap";
const td = "border border-[#e2e8f0] px-2 py-1";

/**
 * The Budget Overview index (user, 2026-11-29): every budget as one line —
 * SL, Factory, Buyer, Brand, Job, Order Qty, FOB Price, FOB Value, PO-wise
 * RFI/SD Date — found by typing; its View button opens the overview.
 */
function OverviewList({ rows }) {
  const t = useT("prebudget");
  const [find, setFind] = useState("");
  const needle = find.trim().toLowerCase();
  const shown = needle ? rows.filter((r) => [r.factory, r.buyer, r.brand, r.job_no, r.budget_no].some((v) => String(v ?? "").toLowerCase().includes(needle))) : rows;
  const total = (k) => shown.reduce((a, r) => a + Number(r[k] ?? 0), 0);
  const heads = [
    ["sl", t("overview.c.sl"), "text-center"],
    ["factory", t("overview.c2.factory"), "text-left"],
    ["buyer", t("overview.c.buyer"), "text-left"],
    ["brand", t("overview.c.brand"), "text-left"],
    ["job", t("overview.c2.job"), "text-left"],
    ["order_qty", t("overview.c.order_qty"), "text-right"],
    ["fob_price", t("overview.c.fob_price"), "text-right"],
    ["fob_value", t("overview.c.fob_value"), "text-right"],
    ["rfi", t("overview.c.rfi_sd_date"), "text-left"],
    ["view", "", "text-center"],
  ];

  return (
    <section className="rounded-lg border border-border bg-surface p-3 text-[12px]">
      <div className="mb-3 flex flex-wrap items-center gap-3">
        <h2 className="text-[15px] font-semibold">
          {t("overview.list_title")} <span className="font-normal text-foreground-muted">({shown.length})</span>
        </h2>
        <span className="relative ml-auto">
          <Search className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-foreground-subtle" />
          <input value={find} onChange={(e) => setFind(e.target.value)} placeholder={t("overview.search")} aria-label={t("overview.search")} className="h-8 w-72 rounded border border-border-strong bg-surface pr-2 pl-8 text-[12px]" />
        </span>
      </div>
      <div className="overflow-x-auto">
        <table className="w-full border-collapse text-[11.5px]">
          <thead>
            <tr className="bg-[#1e3a5f] text-white">
              {heads.map(([k, label, align]) => (
                <th key={k} className={`${th} ${align}`}>
                  {label}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {shown.length === 0 ? (
              <tr>
                <td colSpan={heads.length} className="px-3 py-8 text-center text-foreground-muted">
                  {rows.length ? t("overview.none_found") : t("overview.list_empty")}
                </td>
              </tr>
            ) : (
              shown.map((r, i) => (
                <tr key={r.budget_no} title={r.budget_no} className="odd:bg-white even:bg-[#f8fafc] hover:bg-brand-subtle">
                  <td className={`${td} text-center tabular-nums`}>{i + 1}</td>
                  <td className={td}>{r.factory}</td>
                  <td className={`${td} font-semibold`}>{r.buyer}</td>
                  <td className={td}>{r.brand}</td>
                  <td className={`${td} max-w-64 font-semibold text-brand`}>
                    {r.job_no ?? <span className="font-normal text-foreground-subtle">—</span>}
                    {r.reorder_of ? <div className="mt-0.5"><ReorderBadge of={r.reorder_of} /></div> : null}
                  </td>
                  <td className={`${td} text-right tabular-nums`}>{n(r.order_qty)}</td>
                  <td className={`${td} text-right tabular-nums`}>{money(r.fob_price)}</td>
                  <td className={`${td} text-right tabular-nums`}>{money(r.fob_value)}</td>
                  <td className={`${td} whitespace-nowrap`}>
                    {(r.rfi_sd_dates ?? []).map((d) => (
                      <div key={d}>{day(d)}</div>
                    ))}
                  </td>
                  <td className={`${td} text-center`}>
                    <Link href={`${SCREEN}?budget=${encodeURIComponent(r.budget_no)}`} className={buttonVariants({ size: "sm", variant: "outline" })}>
                      <Eye /> {t("overview.view")}
                    </Link>
                  </td>
                </tr>
              ))
            )}
          </tbody>
          {shown.length ? (
            <tfoot>
              <tr className="bg-[#eef2ff] font-bold">
                <td colSpan={5} className={`${th} text-right`}>
                  {t("overview.total")}
                </td>
                <td className={`${th} text-right tabular-nums`}>{n(total("order_qty"))}</td>
                <td className={th} />
                <td className={`${th} text-right tabular-nums`}>{money(total("fob_value"))}</td>
                <td className={th} colSpan={2} />
              </tr>
            </tfoot>
          ) : null}
        </table>
      </div>
    </section>
  );
}

function BudgetOverview({ data }) {
  const t = useT("prebudget");
  const perms = usePbPerms();
  const cols = ["sl", "buyer", "brand", "dept", "style", "job_no", "item", "artwork", "fabrication", "order_color", "size_range", "order_qty", "fob_price", "fob_value", "rfi_sd_date"];
  const right = new Set(["order_qty", "fob_price", "fob_value"]);
  const label = (k) => t(`overview.c.${k}`);

  const print = () =>
    printDocument({
      title: data.title,
      docNo: data.budget_no,
      orientation: "landscape",
      sections: [
        {
          columns: cols.map((k) => ({ label: label(k), align: right.has(k) ? "right" : k === "sl" || k === "artwork" ? "center" : "left", nowrap: ["rfi_sd_date", "job_no", "size_range"].includes(k) })),
          rows: data.rows.map((r) => [
            r.sl, r.buyer, r.brand, r.dept, r.style, r.job_no, r.item, r.artwork_url ? { img: r.artwork_url } : "", r.fabrication, r.order_color, r.size_range,
            n(r.order_qty), money(r.fob_price), money(r.fob_value), (r.rfi_sd_dates ?? []).map(day).join(", "),
          ]),
          foot: [[{ v: t("overview.total"), bold: true }, "", "", "", "", "", "", "", "", "", "", { v: n(data.totals.order_qty), bold: true }, "", { v: money(data.totals.fob_value), bold: true }, ""]],
          empty: t("overview.empty"),
        },
      ],
    });

  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <section className="flex flex-wrap items-center gap-2 rounded-lg border border-border bg-surface p-3">
        <Link href={SCREEN} className={buttonVariants({ size: "sm", variant: "outline" })}>
          <ArrowLeft /> {t("overview.back")}
        </Link>
        {data ? (
          <span className="ml-auto flex gap-2">
            <Link href={`/pre-budget/create-budget?budget=${encodeURIComponent(data.budget_no)}`} className={buttonVariants({ size: "sm", variant: "outline" })}>
              <Pencil /> {t("work.open_budget")}
            </Link>
            {perms.export ? (
              <a href={`/api/pre-budget/overview-export?budget=${encodeURIComponent(data.budget_no)}`} className={buttonVariants({ size: "sm", variant: "outline" })}>
                <FileSpreadsheet /> {t("overview.excel")}
              </a>
            ) : null}
            {perms.print ? (
              <Button type="button" size="sm" onClick={print}>
                <Printer /> {t("overview.print")}
              </Button>
            ) : null}
          </span>
        ) : null}
      </section>

      {data ? (
        <section className="rounded-lg border border-border bg-surface p-4">
          <h2 className="text-center text-[17px] font-bold text-foreground">{data.title}</h2>
          <p className="mt-0.5 text-center text-[12px] text-foreground-muted">
            {data.budget_no}
            {data.contract_no ? ` · ${t("budget.contract_no")}: ${data.contract_no}` : ""} · {t(`budget.status.${data.status}`)}
          </p>
          <div className="mt-4 overflow-x-auto">
            <table className="w-full border-collapse text-[11.5px]">
              <thead>
                <tr className="bg-[#1e3a5f] text-white">
                  {cols.map((k) => (
                    <th key={k} className={`border border-[#cbd5e1] px-2 py-1.5 font-semibold whitespace-nowrap ${right.has(k) ? "text-right" : k === "sl" || k === "artwork" ? "text-center" : "text-left"}`}>{label(k)}</th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {data.rows.length === 0 ? (
                  <tr>
                    <td colSpan={cols.length} className="px-3 py-6 text-center text-foreground-muted">{t("overview.empty")}</td>
                  </tr>
                ) : (
                  data.rows.map((r) => (
                    <tr key={r.sl} className="odd:bg-white even:bg-[#f8fafc]">
                      <td className="border border-[#e2e8f0] px-2 py-1 text-center tabular-nums">{r.sl}</td>
                      <td className="border border-[#e2e8f0] px-2 py-1">{r.buyer}</td>
                      <td className="border border-[#e2e8f0] px-2 py-1">{r.brand}</td>
                      <td className="border border-[#e2e8f0] px-2 py-1">{r.dept}</td>
                      <td className="border border-[#e2e8f0] px-2 py-1 font-semibold">{r.style}</td>
                      <td className="border border-[#e2e8f0] px-2 py-1 whitespace-nowrap">{r.job_no}</td>
                      <td className="border border-[#e2e8f0] px-2 py-1">{r.item}</td>
                      <td className="border border-[#e2e8f0] px-1 py-1 text-center">
                        {r.artwork_url ? (
                          // eslint-disable-next-line @next/next/no-img-element
                          <a href={r.artwork_url} target="_blank" rel="noreferrer"><img src={r.artwork_url} alt={r.style ?? ""} className="mx-auto max-h-12 max-w-16 object-contain" /></a>
                        ) : null}
                      </td>
                      <td className="border border-[#e2e8f0] px-2 py-1 min-w-40">{r.fabrication}</td>
                      <td className="border border-[#e2e8f0] px-2 py-1 min-w-28">{r.order_color}</td>
                      <td className="border border-[#e2e8f0] px-2 py-1 min-w-28">{r.size_range ?? <span className="text-foreground-subtle">—</span>}</td>
                      <td className="border border-[#e2e8f0] px-2 py-1 text-right tabular-nums">{n(r.order_qty)}</td>
                      <td className="border border-[#e2e8f0] px-2 py-1 text-right tabular-nums">{money(r.fob_price)}</td>
                      <td className="border border-[#e2e8f0] px-2 py-1 text-right tabular-nums">{money(r.fob_value)}</td>
                      <td className="border border-[#e2e8f0] px-2 py-1 whitespace-nowrap">{(r.rfi_sd_dates ?? []).map((d) => <div key={d}>{day(d)}</div>)}</td>
                    </tr>
                  ))
                )}
              </tbody>
              {data.rows.length ? (
                <tfoot>
                  <tr className="bg-[#eef2ff] font-bold">
                    <td colSpan={11} className="border border-[#cbd5e1] px-2 py-1.5 text-right">{t("overview.total")}</td>
                    <td className="border border-[#cbd5e1] px-2 py-1.5 text-right tabular-nums">{n(data.totals.order_qty)}</td>
                    <td className="border border-[#cbd5e1] px-2 py-1.5" />
                    <td className="border border-[#cbd5e1] px-2 py-1.5 text-right tabular-nums">{money(data.totals.fob_value)}</td>
                    <td className="border border-[#cbd5e1] px-2 py-1.5" />
                  </tr>
                </tfoot>
              ) : null}
            </table>
          </div>
        </section>
      ) : (
        <section className="rounded-lg border border-dashed border-border bg-surface px-4 py-10 text-center text-foreground-muted">{t("overview.choose")}</section>
      )}
    </div>
  );
}

export { BudgetOverview, OverviewList };
