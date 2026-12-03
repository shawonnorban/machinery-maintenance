"use client";

import { Fragment, useMemo, useState, useTransition } from "react";
import { Car, CheckCircle2, Download, Eye, FileSpreadsheet, LayoutList, ListChecks, Printer, Search, X } from "lucide-react";
import { cn } from "@/lib/utils";
import { Button } from "@/components/ui/button";
import { SearchingData } from "@/components/erp/searching-data";
import { RecordsGrid } from "@/components/erp/records-grid";
import { useToastManager } from "@/components/ui/toast";
import { Modal } from "@/components/ui/modal";
import { useT } from "@/lib/i18n";
import { printDocument } from "@/lib/print-document";
import { billStatement, billSummary } from "@/app/(app)/transport/[screen]/actions";
import { HistoryDialog, PostingDialog, PostingListsDialog, PostingPill, printPostingSheet } from "./bill-posting";
import { BillEditDialog, ReasonDialog } from "./corrections";
import { billCancel } from "@/app/(app)/transport/[screen]/actions";

const money = (value) => Number(value ?? 0).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const qty = (value) => (value === null || value === undefined ? "" : Number(value).toLocaleString("en-US", { maximumFractionDigits: 3 }));
const MON = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
const day = (iso) => (iso ? `${iso.slice(8, 10)}-${MON[Number(iso.slice(5, 7)) - 1]}-${iso.slice(2, 4)}` : "—");
const esc = (v) => String(v ?? "").replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;").replaceAll('"', "&quot;");

/**
 * Transport → Maintenance Bills (AnnotechERP 39), laid out as Transport keeps
 * it today in Vehicle_Maitanance_Information.xlsx (user, 2026-12-03: the old
 * grouped tabs were not liked). The vehicles down the left, as the workbook's
 * sheet tabs — each with its bills and total; the chosen one's statement on
 * the right: "Summary Of Vehicle Maintenance · Car No", the bills grouped by
 * "Month Of" (newest first), each bill's number, date and workshop beside all
 * its lines (type of maintenance, qty, unit, amount), a Sub Total under each
 * month and the Grand Total. "All Vehicles" lists every vehicle's totals.
 * Searching Data (dates, bill / workshop / item) narrows both. Print gives
 * the statement on paper; Excel the very workbook — this vehicle, or every
 * vehicle a sheet each.
 *
 * Posting (user, 2026-12-03): posting a bill is handing it to Accounts — the
 * rest is Accounts' on its own page. Every bill shows Not posted or Posted;
 * Transport ticks bills and posts them on a posting list (printed, signed for
 * by Accounts); old bills are posted the same way with the day put in by hand.
 */
function MaintenanceBills({ initial, lists, workshops = [] }) {
  const t = useT("transport");
  const toast = useToastManager();
  // The four dropdowns, each taking several (user, 2026-12-03): year, bill no, workshop, item.
  const [filters, setFilters] = useState({ years: [], bill_nos: [], workshops: [], items: [], posting: [] });
  const [groups, setGroups] = useState(initial);
  const [picked, setPicked] = useState(null); // a registration no, or null for All Vehicles
  const [statement, setStatement] = useState(null);
  const [find, setFind] = useState("");
  const [ticked, setTicked] = useState(() => new Set()); // bill ids
  const [dialog, setDialog] = useState(false);
  const [history, setHistory] = useState(null); // a bill
  const [listsOpen, setListsOpen] = useState(false);
  const [postedSheet, setPostedSheet] = useState(null);
  const [fixing, setFixing] = useState(null); // {bill, kind: "edit"|"cancel"}
  const can = groups?.can ?? { post: false, edit: false };
  const allBills = useMemo(() => (statement?.months ?? []).flatMap((m) => m.bills), [statement]);
  const tickedBills = allBills.filter((b) => ticked.has(b.id));
  const toPost = tickedBills.filter((b) => b.posting.status !== "POSTED");
  const mayTick = (b) => can.post && b.posting.status !== "POSTED";
  const tick = (id, on) =>
    setTicked((current) => {
      const next = new Set(current);
      if (on) next.add(id);
      else next.delete(id);
      return next;
    });

  /** After a posting or an undo: the vehicles' totals and the open statement asked again. */
  function reloadAll() {
    setTicked(new Set());
    search(filters);
  }
  const [pending, startTransition] = useTransition();

  const vehicles = useMemo(() => {
    const needle = find.trim().toLowerCase();
    const rows = [...(groups?.rows ?? [])].sort((a, b) => a.key.localeCompare(b.key));
    return needle ? rows.filter((r) => `${r.key} ${r.detail ?? ""}`.toLowerCase().includes(needle)) : rows;
  }, [groups, find]);

  function loadStatement(reg, values) {
    startTransition(async () => {
      const result = await billStatement(reg, values);
      if (result.status !== "ok") {
        toast.add({ title: result.message, type: "danger" });
        return;
      }
      setStatement(result.data);
    });
  }

  function pick(reg) {
    setPicked(reg);
    setTicked(new Set());
    if (reg) loadStatement(reg, filters);
    else setStatement(null);
  }

  function search(values) {
    setFilters(values);
    startTransition(async () => {
      const result = await billSummary("reg_no", values);
      if (result.status === "ok") setGroups(result.data);
      else toast.add({ title: result.message, type: "danger" });
      if (picked) {
        const next = await billStatement(picked, values);
        if (next.status === "ok") setStatement(next.data);
      }
    });
  }

  function excel(all) {
    const query = new URLSearchParams();
    if (!all && picked) query.append("vehicle", picked);
    for (const [key, list] of Object.entries(filters)) (list ?? []).forEach((v) => query.append(`${key}[]`, v));
    if (all) toast.add({ title: t("bill.excel_wait"), type: "info" });
    // A file to save, not a page: through a link, so the screen stays.
    const link = document.createElement("a");
    link.href = `/api/transport/maintenance-export?${query}`;
    link.download = "";
    document.body.appendChild(link);
    link.click();
    link.remove();
  }

  function print() {
    if (!statement) return;
    const cols = ["bill_no", "date", "workshop", "type", "qty", "unit", "amount", "posting"].map((k) => t(`bill.col.${k}`));
    const postingText = (p) => (p.status === "POSTED" ? `${t("post.status.POSTED")} ${day(p.posted_on)}${p.posting_no ? ` · ${p.posting_no}` : ""}` : t("post.status.NONE"));
    let body = "";
    for (const month of statement.months) {
      body += `<tr><td colspan="8" style="background:#eef2ff;font-weight:700">${esc(t("bill.month_of", { month: month.label }))}</td></tr>`;
      for (const b of month.bills) {
        b.lines.forEach((line, i) => {
          const head = i === 0 ? `<td rowspan="${b.lines.length}" class="c" style="vertical-align:middle">${esc(b.bill_no)}</td><td rowspan="${b.lines.length}" class="c nw" style="vertical-align:middle">${esc(day(b.bill_date))}</td><td rowspan="${b.lines.length}" class="c" style="vertical-align:middle">${esc(b.workshop || "—")}</td>` : "";
          const tail = i === 0 ? `<td rowspan="${b.lines.length}" style="vertical-align:middle;font-size:9.5px">${esc(postingText(b.posting))}</td>` : "";
          body += `<tr>${head}<td>${esc(line.item)}</td><td class="r">${esc(qty(line.qty))}</td><td>${esc(line.unit ?? "")}</td><td class="r">${esc(money(line.amount))}</td>${tail}</tr>`;
        });
      }
      body += `<tr style="background:#f3f4f6;font-weight:700"><td colspan="6" class="r">${esc(t("bill.sub_total"))}</td><td class="r">${esc(money(month.subtotal))}</td><td></td></tr>`;
    }
    body += `<tr style="background:#e0e7ff;font-weight:700"><td colspan="6" class="r">${esc(t("bill.grand_total"))}</td><td class="r">${esc(money(statement.total))}</td><td></td></tr>`;
    const widths = ["12%", "8%", "14%", "31%", "5%", "5%", "11%", "14%"].map((w) => `<col style="width:${w}">`).join("");
    printDocument({
      title: t("bill.statement_title"),
      docNo: statement.reg_no,
      meta: [
        [t("bill.car_no"), statement.reg_no],
        [t("f.vehicle_name"), statement.vehicle],
        [t("bill.kpi.bills"), statement.bills],
        [t("bill.kpi.total"), money(statement.total)],
        [t("post.status.NONE"), money(statement.posting?.none)],
        ...(filters.years?.length ? [[t("bill.year"), filters.years.join(", ")]] : []),
        ...(filters.workshops?.length ? [[t("bill.workshop"), filters.workshops.join(", ")]] : []),
      ],
      metaColumns: 4,
      blocks: [{ html: `<table class="grid dense"><colgroup>${widths}</colgroup><thead><tr>${cols.map((c, i) => `<th${i === 4 || i === 6 ? ' style="text-align:right"' : ""}>${esc(c)}</th>`).join("")}</tr></thead><tbody>${body}</tbody></table>` }],
    });
  }

  const overviewRows = (groups?.rows ?? []).map((r) => ({ ...r, id: r.key }));

  return (
    <div className="flex flex-col gap-4">
      <SearchingData
        title={t("bill.filters")}
        values={filters}
        onSearch={search}
        onRefresh={() => search(filters)}
        inline
        fields={[
          { name: "years", label: t("bill.year"), type: "multi", options: (lists?.years ?? []).map((y) => ({ value: String(y), label: String(y) })) },
          { name: "bill_nos", label: t("bill.bill_no"), type: "multi", limit: 100, options: (lists?.bill_nos ?? []).map((v) => ({ value: v, label: v })) },
          { name: "workshops", label: t("bill.workshop"), type: "multi", limit: 100, options: (lists?.workshops ?? []).map((v) => ({ value: v, label: v })) },
          { name: "items", label: t("bill.item"), type: "multi", limit: 100, options: (lists?.items ?? []).map((v) => ({ value: v, label: v })) },
          { name: "posting", label: t("post.filter"), type: "multi", options: ["NONE", "POSTED"].map((v) => ({ value: v, label: t(`post.status.${v}`) })) },
        ]}
      />

      <div className="grid items-start gap-4 lg:grid-cols-[300px_minmax(0,1fr)]">
        {/* The vehicles — the workbook's sheet tabs. */}
        <aside className="flex flex-col overflow-hidden rounded-xl border border-border bg-surface lg:sticky lg:top-4">
          <div className="flex flex-col gap-2 border-b border-border p-3">
            <p className="text-sm font-semibold text-foreground">{t("bill.vehicles_title", { count: groups?.rows?.length ?? 0 })}</p>
            <label className="flex items-center gap-2 rounded-md border border-border-strong bg-surface px-2.5 py-1.5 focus-within:border-brand">
              <Search className="size-4 text-foreground-subtle" />
              <input value={find} onChange={(e) => setFind(e.target.value)} placeholder={t("bill.find_vehicle")} aria-label={t("bill.find_vehicle")} className="w-full bg-transparent text-sm outline-none" />
            </label>
          </div>
          <nav className="flex max-h-[calc(100vh-260px)] flex-col overflow-y-auto p-1.5" aria-label={t("bill.vehicles_title", { count: groups?.rows?.length ?? 0 })}>
            <button
              type="button"
              onClick={() => pick(null)}
              aria-current={picked === null ? "page" : undefined}
              className={cn("flex items-center gap-2.5 rounded-lg px-3 py-2 text-left text-sm", picked === null ? "bg-brand text-brand-foreground" : "hover:bg-surface-muted")}
            >
              <LayoutList className="size-4 shrink-0" />
              <span className="flex-1 font-semibold">{t("bill.all")}</span>
              <span className={cn("text-xs tabular-nums", picked === null ? "text-brand-foreground/80" : "text-foreground-muted")}>{money(groups?.summary?.amount)}</span>
            </button>
            {vehicles.map((v) => {
              const on = picked === v.key;
              return (
                <button
                  key={v.key}
                  type="button"
                  onClick={() => pick(v.key)}
                  aria-current={on ? "page" : undefined}
                  className={cn("flex items-center gap-2.5 rounded-lg border-l-4 px-3 py-2 text-left", on ? "border-brand bg-brand-subtle" : "border-transparent hover:bg-surface-muted")}
                >
                  <Car className={cn("size-4 shrink-0", on ? "text-brand" : "text-foreground-subtle")} />
                  <span className="flex min-w-0 flex-1 flex-col">
                    <span className={cn("font-mono text-[13px] font-semibold", on ? "text-brand" : "text-foreground")}>{v.key}</span>
                    <span className="truncate text-xs text-foreground-muted">{v.detail}</span>
                  </span>
                  <span className="flex flex-col items-end">
                    <span className="text-xs font-semibold text-foreground tabular-nums">{money(v.amount)}</span>
                    <span className="text-[11px] text-foreground-muted">{t("bill.n_bills", { n: v.bills })}</span>
                    {Number(v.unposted) > 0 ? <span className="text-[11px] font-medium text-warning tabular-nums">{t("post.left_unposted", { amount: money(v.unposted) })}</span> : null}
                  </span>
                </button>
              );
            })}
          </nav>
        </aside>

        <section className={cn("flex min-w-0 flex-col gap-4 transition-opacity", pending && "opacity-60")} aria-busy={pending || undefined}>
          {picked === null ? (
            <RecordsGrid
              exportName="maintenance-by-vehicle"
              rows={overviewRows}
              header={{
                title: t("bill.overview_title", { count: overviewRows.length }),
                exportLabel: t("bill.excel"),
                action: (
                  <>
                    <Button variant="outline" size="sm" onClick={() => setListsOpen(true)}>
                      <ListChecks className="size-4" />
                      {t("post.lists_btn")}
                    </Button>
                    <Button variant="outline" size="sm" onClick={() => excel(true)}>
                      <FileSpreadsheet className="size-4" />
                      {t("bill.excel_all")}
                    </Button>
                  </>
                ),
              }}
              emptyText={t("bill.empty")}
              columns={[
                { key: "key", label: t("bill.car_no"), type: "mono" },
                { key: "detail", label: t("f.vehicle_name") },
                { key: "bills", label: t("bill.bills"), type: "number" },
                { key: "workshops", label: t("bill.workshops"), type: "number" },
                { key: "amount", label: t("bill.grand_total"), type: "number", format: money },
                { key: "unposted", label: t("post.status.NONE"), type: "number", format: money },
                { key: "first_date", label: t("bill.first"), type: "date" },
                { key: "last_date", label: t("bill.last"), type: "date" },
              ]}
              rowActions={[{ key: "view", label: t("view"), icon: <Eye className="size-4" />, onClick: (row) => pick(row.key) }]}
            />
          ) : statement === null ? (
            <div className="rounded-xl border border-border bg-surface p-10 text-center text-sm text-foreground-muted">{pending ? t("bill.loading") : t("bill.no_bills")}</div>
          ) : (
            <div className="flex flex-col gap-4 rounded-xl border border-border bg-surface p-4 sm:p-5">
              {/* The workbook's heading. */}
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex flex-col gap-0.5">
                  <p className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{t("bill.statement_title")}</p>
                  <h2 className="text-xl font-bold text-foreground">
                    {t("bill.car_no")} : <span className="font-mono">{statement.reg_no}</span>
                  </h2>
                  <p className="text-sm text-foreground-muted">{statement.vehicle}</p>
                </div>
                <div className="flex flex-wrap gap-2">
                  <Button variant="outline" size="sm" onClick={print}>
                    <Printer className="size-4" />
                    {t("bill.print")}
                  </Button>
                  <Button variant="outline" size="sm" onClick={() => excel(false)}>
                    <Download className="size-4" />
                    {t("bill.excel")}
                  </Button>
                  <Button variant="outline" size="sm" onClick={() => excel(true)}>
                    <FileSpreadsheet className="size-4" />
                    {t("bill.excel_all")}
                  </Button>
                </div>
              </div>

              <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
                {[
                  [t("bill.kpi.bills"), statement.bills.toLocaleString("en-US"), ""],
                  [t("bill.kpi.total"), money(statement.total), ""],
                  [t("bill.kpi.last"), day(statement.last_date), ""],
                  [t("post.status.NONE"), money(statement.posting?.none), "text-warning"],
                  [t("post.status.POSTED"), money(statement.posting?.posted), "text-success"],
                ].map(([label, value, tone]) => (
                  <div key={label} className="rounded-lg border border-border bg-surface-muted/50 px-4 py-3">
                    <p className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{label}</p>
                    <p className={cn("mt-1 text-lg font-semibold tabular-nums", tone || "text-foreground")}>{value}</p>
                  </div>
                ))}
              </div>

              {/* Posting to Accounts: tick bills, then post them (hand them over). */}
              {can.post ? (
                <div className="flex flex-wrap items-center gap-2 rounded-lg border border-border bg-surface-muted/40 px-3 py-2">
                  <Button variant="ghost" size="sm" onClick={() => setTicked(new Set(allBills.filter(mayTick).map((b) => b.id)))}>
                    <ListChecks className="size-4" />
                    {t("post.tick_open")}
                  </Button>
                  {ticked.size ? (
                    <Button variant="ghost" size="sm" onClick={() => setTicked(new Set())}>
                      <X className="size-4" />
                      {t("post.untick", { n: ticked.size })}
                    </Button>
                  ) : null}
                  <span className="flex-1" />
                  <Button size="sm" variant="success" onClick={() => setDialog(true)} disabled={toPost.length === 0}>
                    <CheckCircle2 className="size-4" />
                    {t("post.post_n", { n: toPost.length })}
                  </Button>
                  <Button size="sm" variant="outline" onClick={() => setListsOpen(true)}>
                    <ListChecks className="size-4" />
                    {t("post.lists_btn")}
                  </Button>
                </div>
              ) : null}

              <div className="overflow-x-auto rounded-lg border border-border">
                <table className="w-full min-w-[860px] border-collapse text-sm">
                  <thead>
                    <tr className="bg-brand text-left text-brand-foreground">
                      {["bill_no", "date", "workshop", "type", "qty", "unit", "amount"].map((k) => (
                        <th key={k} className={cn("border-l border-white/20 px-3 py-2.5 text-xs font-semibold tracking-wide whitespace-nowrap uppercase first:border-l-0", (k === "qty" || k === "amount") && "text-right")}>
                          {t(`bill.col.${k}`)}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {statement.months.map((month) => (
                      <Fragment key={month.key}>
                        <tr className="bg-brand-subtle">
                          <td colSpan={7} className="border-t border-border px-3 py-2 font-semibold text-brand">
                            {t("bill.month_of", { month: month.label })}
                          </td>
                        </tr>
                        {month.bills.map((b) =>
                          b.lines.map((line, i) => (
                            <tr key={`${b.id}-${i}`} className="border-t border-border/70 hover:bg-surface-muted/40">
                              {i === 0 ? (
                                <>
                                  <td rowSpan={b.lines.length} className={cn("border-r border-border/70 px-3 py-1.5 text-center align-middle font-medium", ticked.has(b.id) && "bg-brand-subtle")}>
                                    {/* The bill no, its tick and — under it — where it stands with Accounts. */}
                                    <div className="flex flex-col items-center gap-1.5">
                                      <label className="flex items-center gap-2">
                                        {mayTick(b) ? <input type="checkbox" className="size-4 accent-[var(--color-brand)]" checked={ticked.has(b.id)} onChange={(e) => tick(b.id, e.target.checked)} aria-label={t("post.tick_bill", { no: b.bill_no })} /> : null}
                                        <span>{b.bill_no}</span>
                                      </label>
                                      <PostingPill posting={b.posting} onOpen={() => setHistory(b)} center />
                                    </div>
                                  </td>
                                  <td rowSpan={b.lines.length} className="border-r border-border/70 px-3 py-1.5 text-center align-middle whitespace-nowrap tabular-nums">{day(b.bill_date)}</td>
                                  <td rowSpan={b.lines.length} className="border-r border-border/70 px-3 py-1.5 text-center align-middle">{b.workshop || "—"}</td>
                                </>
                              ) : null}
                              <td className="px-3 py-1.5">{line.item}</td>
                              <td className="px-3 py-1.5 text-right tabular-nums">{qty(line.qty)}</td>
                              <td className="px-3 py-1.5 text-foreground-muted">{line.unit ?? ""}</td>
                              <td className="px-3 py-1.5 text-right tabular-nums">{money(line.amount)}</td>
                            </tr>
                          )),
                        )}
                        <tr className="border-t border-border bg-surface-muted font-semibold">
                          <td colSpan={6} className="px-3 py-2 text-right">
                            {t("bill.sub_total")}
                          </td>
                          <td className="px-3 py-2 text-right tabular-nums">{money(month.subtotal)}</td>
                        </tr>
                      </Fragment>
                    ))}
                    <tr className="border-t-2 border-brand bg-brand-subtle text-base font-bold text-brand">
                      <td colSpan={6} className="px-3 py-2.5 text-right">
                        {t("bill.grand_total")}
                      </td>
                      <td className="px-3 py-2.5 text-right tabular-nums">{money(statement.total)}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          )}
        </section>
      </div>

      {dialog ? (
        <PostingDialog
          bills={toPost}
          onClose={() => setDialog(false)}
          onDone={(sheet) => {
            setDialog(false);
            setPostedSheet(sheet);
            reloadAll();
          }}
        />
      ) : null}
      {history ? (
        <HistoryDialog
          bill={history}
          can={can}
          onClose={() => setHistory(null)}
          onDone={() => {
            setHistory(null);
            reloadAll();
          }}
          onEdit={() => {
            setFixing({ bill: history, kind: "edit" });
            setHistory(null);
          }}
          onCancel={() => {
            setFixing({ bill: history, kind: "cancel" });
            setHistory(null);
          }}
        />
      ) : null}
      {fixing?.kind === "edit" ? (
        <BillEditDialog
          bill={fixing.bill}
          workshops={workshops}
          onClose={() => setFixing(null)}
          onDone={() => {
            setFixing(null);
            reloadAll();
          }}
        />
      ) : null}
      {fixing?.kind === "cancel" ? (
        <ReasonDialog
          title={t("fix.cancel_bill_title", { no: fixing.bill.bill_no })}
          description={t("fix.cancel_bill_hint")}
          confirmLabel={t("fix.cancel_bill")}
          run={(reason) => billCancel(fixing.bill.id, reason)}
          onClose={() => setFixing(null)}
          onDone={() => {
            setFixing(null);
            reloadAll();
          }}
        />
      ) : null}
      {listsOpen ? <PostingListsDialog onClose={() => setListsOpen(false)} /> : null}
      {postedSheet ? (
        <Modal open onOpenChange={(next) => !next && setPostedSheet(null)} title={t("post.made_title", { no: postedSheet.posting_no })} description={t("post.made_desc", { n: postedSheet.bills.length, amount: money(postedSheet.amount) })}>
          <div className="flex justify-end gap-2">
            <Button variant="outline" onClick={() => setPostedSheet(null)}>
              {t("bill.close")}
            </Button>
            <Button onClick={() => printPostingSheet(postedSheet, t)}>
              <Printer className="size-4" />
              {t("post.print_sheet")}
            </Button>
          </div>
        </Modal>
      ) : null}
    </div>
  );
}

export { MaintenanceBills };
