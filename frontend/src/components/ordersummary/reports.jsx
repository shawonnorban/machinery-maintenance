"use client";

import { Fragment, useEffect, useRef, useState } from "react";
import { usePathname, useRouter } from "next/navigation";
import { ChevronDown, FileSpreadsheet, Printer, RotateCcw, Search } from "lucide-react";
import { cn } from "@/lib/utils";
import { Button, buttonVariants } from "@/components/ui/button";
import { printDocument } from "@/lib/print-document";
import { useT } from "@/lib/i18n";
import { shortDate } from "./common";

/*
 * Order Summary's reports (AnnotechERP 32), Norban's: Pending Summary (LDD
 * or RFI wise in one page, user 2026-12-01 — fabric or trims booking, base
 * hanger, black seal, FFP/GSS as tabs — most urgent first), Buyer Month Wise (the
 * book's eight pivots: buyer → dept, item, order type or a status, by month of
 * LDD/ETD or RFI/SD, many values per filter) and the Audit Log.
 */

const n0 = (v) => Number(v ?? 0).toLocaleString("en-US", { maximumFractionDigits: 0 });
const usd = (v) => `${Number(v ?? 0) < 0 ? "-" : ""}$${Math.abs(Number(v ?? 0)).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const URGENCY = { critical: "bg-danger text-white", high: "bg-[#fb923c] text-white", medium: "bg-[#fde047]", low: "bg-success-subtle text-success", none: "bg-surface-muted" };

function useGo() {
  const router = useRouter();
  const pathname = usePathname();
  return (values) => {
    const p = new URLSearchParams(Object.entries(values).filter(([, v]) => v !== "" && v !== null && v !== undefined));
    router.push(`${pathname}${p.size ? `?${p}` : ""}`, { scroll: false });
  };
}

function Filters({ fields, values, onApply, t, extra }) {
  const [draft, setDraft] = useState(values);
  return (
    <form className="flex flex-wrap items-end gap-3 rounded-lg border border-border bg-surface p-3 text-[12px]" onSubmit={(e) => { e.preventDefault(); onApply(draft); }}>
      {fields.map((f) => (
        <label key={f.name} className="flex flex-col gap-1 font-semibold">
          {f.label}
          {f.options ? (
            <select className="h-8 min-w-44 rounded border border-border bg-surface px-2" value={draft[f.name] ?? ""} onChange={(e) => setDraft((d) => ({ ...d, [f.name]: e.target.value }))}>
              {f.all === false ? null : <option value="">{t("sheet.all")}</option>}
              {f.options.map((o) => (
                <option key={o.value} value={o.value}>
                  {o.label}
                </option>
              ))}
            </select>
          ) : (
            <input type={f.type ?? "text"} className="h-8 rounded border border-border bg-surface px-2" value={draft[f.name] ?? ""} onChange={(e) => setDraft((d) => ({ ...d, [f.name]: e.target.value }))} />
          )}
        </label>
      ))}
      <Button type="submit" size="sm">
        <Search /> {t("sheet.filter")}
      </Button>
      <Button type="button" size="sm" variant="outline" onClick={() => onApply({})}>
        <RotateCcw /> {t("sheet.clear")}
      </Button>
      {extra}
    </form>
  );
}

const URGENCY_KEYS = ["critical", "high", "medium", "low", "none"];
const PENDING_FILTER_KEYS = ["buyer", "order_type", "season", "department", "item", "factory", "merchandiser"];

/** Days to the date in words: "24 days over" (red), "Today", "5 days left". */
function daysText(t, d) {
  if (d === null || d === undefined) return "—";
  if (d < 0) return t("report.days_over", { n: -d });
  if (d === 0) return t("report.days_today");
  return t("report.days_left", { n: d });
}

/**
 * Pending Summary (user, 2026-12-01): LDD and RFI wise in one page — By
 * LDD/ETD or RFI/SD, the five reports as tabs (every report came in one
 * answer, so a tab opens at once), urgency cards that filter, what is pending
 * in words with the report's own dates (a blank one marked), each buyer's
 * rows under its name with a subtotal, many values per filter, Print and Excel.
 */
function PendingSummary({ data, query }) {
  const t = useT("ordersummary");
  const router = useRouter();
  const pathname = usePathname();
  const basis = data.basis;
  const dateLabel = t(basis === "rfi" ? "report.rfi_date" : "report.ldd_date");
  const [type, setTypeState] = useState(data.type);
  const setType = (v) => {
    setTypeState(v);
    const p = new URLSearchParams(window.location.search);
    p.set("type", v);
    window.history.replaceState(window.history.state, "", `${pathname}?${p}`);
  };
  const [urgency, setUrgency] = useState(listOf(query, "urgency"));
  const [grouped, setGrouped] = useState(true);
  const [draft, setDraft] = useState(() => ({ ...Object.fromEntries(PENDING_FILTER_KEYS.map((k) => [k, listOf(query, k)])), from: query.from ?? "", to: query.to ?? "" }));
  const go = (next) => {
    const p = new URLSearchParams();
    p.set("basis", next.basis ?? basis);
    p.set("type", type);
    const f = { ...draft, ...next };
    for (const k of PENDING_FILTER_KEYS) for (const v of f[k] ?? []) p.append(`${k}[]`, v);
    if (f.from) p.set("from", f.from);
    if (f.to) p.set("to", f.to);
    router.push(`${pathname}?${p}`, { scroll: false });
  };
  const report = data.reports[type] ?? { rows: [], counts: {}, summary: {}, buyers: [] };
  const details = data.details[type] ?? [];
  const rows = urgency.length ? report.rows.filter((r) => urgency.includes(r.urgency)) : report.rows;
  const total = (list) => ({ orders: list.length, styles: new Set(list.flatMap((r) => String(r.style || "").split(", ")).filter(Boolean)).size, qty: list.reduce((a, r) => a + Number(r.qty ?? 0), 0), value: list.reduce((a, r) => a + Number(r.value ?? 0), 0) });
  const sum = total(rows);
  const groups = grouped ? Object.entries(rows.reduce((acc, r) => ((acc[r.buyer || "—"] ??= []).push(r), acc), {})).sort(([a], [b]) => a.localeCompare(b)) : [["", rows]];
  const detailCell = (r, d) => {
    const v = r.details?.[d.key];
    if (d.date) return v ? shortDate(v) : <span className="rounded bg-danger-subtle px-1.5 py-0.5 text-[11px] font-semibold text-danger">{t("report.missing")}</span>;
    return v || "—";
  };
  const exportUrl = () => {
    const p = new URLSearchParams({ kind: "pending", basis, type });
    for (const k of PENDING_FILTER_KEYS) for (const v of listOf(query, k)) p.append(`${k}[]`, v);
    for (const u of urgency) p.append("urgency[]", u);
    if (query.from) p.set("from", query.from);
    if (query.to) p.set("to", query.to);
    return `/api/order-summary/export?${p}`;
  };
  const head = [t("report.urgency"), t("report.buyer"), t("report.department"), t("report.item"), t("report.style"), t("report.job"), t("report.po"), dateLabel, t("report.days"), t("report.what_pending"), ...details.map((d) => d.label), t("report.qty"), t("report.value"), t("report.merchandiser")];
  const print = () =>
    printDocument({
      title: `${t("screens.pending")} — ${t(`report.type.${type}`)}`,
      subtitle: `${dateLabel} · ${t("report.orders")}: ${sum.orders} · ${t("dash.styles")}: ${sum.styles}`,
      orientation: "landscape",
      sections: groups.map(([buyer, list]) => {
        const g = total(list);
        return {
          title: buyer || undefined,
          dense: true,
          columns: head.map((label, i) => ({ label, align: i === 8 || i >= head.length - 3 && i < head.length - 1 ? "right" : undefined })),
          rows: list.map((r) => [t(`report.u_${r.urgency}`), r.buyer, r.department, r.item, r.style, r.job_no, r.po, shortDate(r.date), daysText(t, r.days), t(`report.p_${r.pending}`), ...details.map((d) => (d.date ? (r.details?.[d.key] ? shortDate(r.details[d.key]) : t("report.missing")) : r.details?.[d.key] || "")), n0(r.qty), usd(r.value), r.merchandiser]),
          foot: [[{ v: `${grouped ? t("report.subtotal") : t("report.total")} — ${g.orders} ${t("report.orders")}, ${g.styles} ${t("dash.styles")}`, bold: true }, ...Array(head.length - 4).fill(""), { v: n0(g.qty), bold: true, align: "right" }, { v: usd(g.value), bold: true, align: "right" }, ""]],
          empty: t("report.empty"),
        };
      }),
    });
  const cols = head.length;
  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <div className="grid grid-cols-2 gap-2 md:grid-cols-9">
        {URGENCY_KEYS.map((u) => {
          const on = urgency.includes(u);
          return (
            <button key={u} type="button" title={t("report.card_hint")} onClick={() => setUrgency((cur) => (cur.includes(u) ? cur.filter((x) => x !== u) : [...cur, u]))}
              className={cn("rounded-md px-3 py-2 text-left transition", URGENCY[u], on ? "ring-2 ring-brand ring-offset-2" : urgency.length ? "opacity-50" : "")}>
              <div className="text-xl font-bold tabular-nums">{report.counts?.[u] ?? 0}</div>
              <div className="text-[11px] font-semibold">{t(`report.u_${u}`)}</div>
              <div className="text-[10px] opacity-80">{t(`report.uh_${u}`)}</div>
            </button>
          );
        })}
        <div className="rounded-md border border-border bg-surface px-3 py-2"><div className="text-xl font-bold tabular-nums">{n0(sum.orders)}</div><div className="text-[11px] text-foreground-muted">{t("report.orders")}</div></div>
        <div className="rounded-md border border-border bg-surface px-3 py-2"><div className="text-xl font-bold tabular-nums">{n0(sum.styles)}</div><div className="text-[11px] text-foreground-muted">{t("dash.styles")}</div></div>
        <div className="rounded-md border border-border bg-surface px-3 py-2"><div className="text-xl font-bold tabular-nums">{n0(sum.qty)}</div><div className="text-[11px] text-foreground-muted">{t("report.qty")}</div></div>
        <div className="rounded-md border border-border bg-surface px-3 py-2"><div className="text-lg font-bold tabular-nums">{usd(sum.value)}</div><div className="text-[11px] text-foreground-muted">{t("report.value")}</div></div>
      </div>
      <div className="flex flex-wrap gap-1 rounded-lg border border-border bg-surface p-1">
        {data.types.map((k) => (
          <button key={k} type="button" onClick={() => setType(k)} className={cn("flex items-center gap-1.5 rounded px-3 py-1.5 font-semibold", type === k ? "bg-brand text-brand-foreground" : "text-foreground-muted hover:bg-surface-muted")}>
            {t(`report.type.${k}`)}
            <span className={cn("rounded-full px-1.5 text-[10px] tabular-nums", type === k ? "bg-white/25" : "bg-surface-muted")}>{data.reports[k]?.rows.length ?? 0}</span>
          </button>
        ))}
      </div>
      <form className="flex flex-wrap items-end gap-3 rounded-lg border border-border bg-surface p-3" onSubmit={(e) => { e.preventDefault(); go({}); }}>
        <label className="flex flex-col gap-1 font-semibold">
          {t("report.basis")}
          <select className="h-8 min-w-32 rounded border border-border bg-surface px-2 font-normal" value={basis} onChange={(e) => go({ basis: e.target.value })}>
            <option value="ldd">{t("report.ldd_date")}</option>
            <option value="rfi">{t("report.rfi_date")}</option>
          </select>
        </label>
        {PENDING_FILTER_KEYS.map((k) => (
          <MultiPick key={k} t={t} label={t(`report.${k}`)} options={data.options?.[k] ?? []} value={draft[k]} onChange={(v) => setDraft((d) => ({ ...d, [k]: v }))} />
        ))}
        <MultiPick t={t} label={t("report.urgency_filter")} options={URGENCY_KEYS} value={urgency} onChange={setUrgency} labelOf={(u) => t(`report.u_${u}`)} />
        <label className="flex flex-col gap-1 font-semibold">
          {t("report.from", { date: dateLabel })}
          <input type="date" className="h-8 rounded border border-border bg-surface px-2 font-normal" value={draft.from} onChange={(e) => setDraft((d) => ({ ...d, from: e.target.value }))} />
        </label>
        <label className="flex flex-col gap-1 font-semibold">
          {t("report.to", { date: dateLabel })}
          <input type="date" className="h-8 rounded border border-border bg-surface px-2 font-normal" value={draft.to} onChange={(e) => setDraft((d) => ({ ...d, to: e.target.value }))} />
        </label>
        <Button type="submit" size="sm">
          <Search /> {t("sheet.filter")}
        </Button>
        <Button type="button" size="sm" variant="outline" onClick={() => { const empty = { ...Object.fromEntries(PENDING_FILTER_KEYS.map((k) => [k, []])), from: "", to: "" }; setDraft(empty); setUrgency([]); go(empty); }}>
          <RotateCcw /> {t("sheet.clear")}
        </Button>
        <div className="ml-auto flex items-center gap-2">
          <label className="flex cursor-pointer items-center gap-1.5 font-semibold">
            <input type="checkbox" checked={grouped} onChange={(e) => setGrouped(e.target.checked)} /> {t("report.by_buyer")}
          </label>
          <Button type="button" size="sm" variant="outline" onClick={print}>
            <Printer /> {t("report.print")}
          </Button>
          <a href={exportUrl()} className={buttonVariants({ size: "sm", variant: "outline" })}>
            <FileSpreadsheet /> {t("report.excel")}
          </a>
        </div>
      </form>
      <section className="overflow-x-auto rounded-lg border border-border bg-surface">
        <table className="w-full text-[12px]">
          <thead className="bg-brand text-brand-foreground">
            <tr>
              {head.map((h, i) => (
                <th key={h} className={cn("px-2 py-2 font-semibold whitespace-nowrap", i === 8 || (i >= cols - 3 && i < cols - 1) ? "text-right" : "text-left")}>{h}</th>
              ))}
            </tr>
          </thead>
          <tbody>
            {rows.length === 0 ? <tr><td colSpan={cols} className="px-4 py-8 text-center text-foreground-muted">{t("report.empty")}</td></tr> : null}
            {groups.map(([buyer, list]) => {
              const g = total(list);
              return (
                <Fragment key={buyer || "_all"}>
                  {grouped ? (
                    <tr className="border-t border-border bg-brand-subtle/60">
                      <td colSpan={cols} className="px-2 py-1.5 font-bold">
                        {buyer} <span className="ml-2 font-normal text-foreground-muted">{g.orders} {t("report.orders")} · {g.styles} {t("dash.styles")}</span>
                      </td>
                    </tr>
                  ) : null}
                  {list.map((r, i) => (
                    <tr key={`${r.serial_no}-${i}`} className="border-t border-border align-top">
                      <td className="px-2 py-1.5"><span className={cn("rounded px-2 py-0.5 text-[11px] font-semibold whitespace-nowrap", URGENCY[r.urgency])}>{t(`report.u_${r.urgency}`)}</span></td>
                      <td className="px-2 py-1.5">{r.buyer}</td>
                      <td className="px-2 py-1.5">{r.department}</td>
                      <td className="px-2 py-1.5">{r.item}</td>
                      <td className="px-2 py-1.5">{r.style}</td>
                      <td className="px-2 py-1.5 whitespace-nowrap">{r.job_no}</td>
                      <td className="px-2 py-1.5">{r.po}</td>
                      <td className="px-2 py-1.5 whitespace-nowrap">{shortDate(r.date)}</td>
                      <td className={cn("px-2 py-1.5 text-right whitespace-nowrap tabular-nums", r.days !== null && r.days < 0 && "font-bold text-danger")}>{daysText(t, r.days)}</td>
                      <td className="px-2 py-1.5 font-medium">{t(`report.p_${r.pending}`)}</td>
                      {details.map((d) => <td key={d.key} className="px-2 py-1.5 whitespace-nowrap">{detailCell(r, d)}</td>)}
                      <td className="px-2 py-1.5 text-right tabular-nums">{n0(r.qty)}</td>
                      <td className="px-2 py-1.5 text-right tabular-nums">{usd(r.value)}</td>
                      <td className="px-2 py-1.5">{r.merchandiser || "—"}</td>
                    </tr>
                  ))}
                  {grouped ? (
                    <tr className="border-t border-border bg-surface-muted/60 font-semibold">
                      <td colSpan={cols - 3} className="px-2 py-1.5 text-right">{t("report.subtotal")} — {buyer}</td>
                      <td className="px-2 py-1.5 text-right tabular-nums">{n0(g.qty)}</td>
                      <td className="px-2 py-1.5 text-right tabular-nums">{usd(g.value)}</td>
                      <td />
                    </tr>
                  ) : null}
                </Fragment>
              );
            })}
            {rows.length ? (
              <tr className="border-t-2 border-brand bg-brand-subtle font-bold">
                <td colSpan={cols - 3} className="px-2 py-2 text-right">{t("report.grand_total")} — {sum.orders} {t("report.orders")}, {sum.styles} {t("dash.styles")}</td>
                <td className="px-2 py-2 text-right tabular-nums">{n0(sum.qty)}</td>
                <td className="px-2 py-2 text-right tabular-nums">{usd(sum.value)}</td>
                <td />
              </tr>
            ) : null}
          </tbody>
        </table>
      </section>
    </div>
  );
}

const MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];

/** Each Buyer Month Wise report's figures (the book's pivots, user 2026-12-01). */
const VIEW_MEASURES = {
  dept: ["qty", "styles", "value", "yarn"], item: ["qty", "styles", "value"], order_type: ["qty"],
  base_hanger: ["styles", "qty"], fit: ["styles", "qty"], ffp: ["styles", "qty"], fabric: ["styles", "qty"], trims: ["styles", "qty"],
};
const MEASURE_TONE = { qty: "", styles: "text-foreground-muted", value: "text-success", yarn: "text-danger" };

/** A filter of many values: the picked ones on a button, a searchable checklist below it. */
function MultiPick({ label, options, value, onChange, t, labelOf = (o) => o }) {
  const [open, setOpen] = useState(false);
  const [q, setQ] = useState("");
  const box = useRef(null);
  useEffect(() => {
    if (!open) return undefined;
    const close = (e) => box.current && !box.current.contains(e.target) && setOpen(false);
    document.addEventListener("mousedown", close);
    return () => document.removeEventListener("mousedown", close);
  }, [open]);
  const shown = options.filter((o) => String(labelOf(o)).toLowerCase().includes(q.toLowerCase())).slice(0, 300);
  const text = value.length === 0 ? t("report.pick_any") : value.length <= 2 ? value.map(labelOf).join(", ") : t("report.picked", { n: value.length });
  return (
    <div ref={box} className="relative flex flex-col gap-1 font-semibold">
      {label}
      <button type="button" onClick={() => setOpen((o) => !o)} className="flex h-8 min-w-40 items-center justify-between gap-2 rounded border border-border bg-surface px-2 text-left font-normal">
        <span className={cn("max-w-48 truncate", value.length === 0 && "text-foreground-muted")}>{text}</span>
        <ChevronDown className="size-3.5 shrink-0" />
      </button>
      {open ? (
        <div className="absolute top-full z-30 mt-1 w-full min-w-56 rounded border border-border bg-surface p-2 font-normal shadow-lg">
          {options.length > 6 ? <input autoFocus className="mb-2 h-7 w-full rounded border border-border px-2" placeholder={t("report.pick_search")} value={q} onChange={(e) => setQ(e.target.value)} /> : null}
          <div className="max-h-60 overflow-auto">
            {shown.length === 0 ? <p className="p-2 text-foreground-muted">{t("report.pick_none")}</p> : null}
            {shown.map((o) => (
              <label key={o} className="flex cursor-pointer items-center gap-2 rounded px-1 py-0.5 hover:bg-surface-muted">
                <input type="checkbox" checked={value.includes(String(o))} onChange={(e) => onChange(e.target.checked ? [...value, String(o)] : value.filter((v) => v !== String(o)))} />
                <span className="truncate">{labelOf(o)}</span>
              </label>
            ))}
          </div>
          {value.length ? (
            <button type="button" className="mt-1 text-[11px] font-semibold text-brand" onClick={() => onChange([])}>
              {t("report.pick_clear")}
            </button>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}

const MANY = ["year", "buyer", "shipment_status", "order_type", "season"];
/** A filter's values from the address (?buyer[]=H%26M&buyer[]=Next, or a plain ?year=2026). */
const listOf = (query, k) => [query[k], query[`${k}[]`]].flat().filter((v) => v !== undefined && v !== null && v !== "").map(String);

function BuyerMonthReport({ basis, data, query }) {
  const t = useT("ordersummary");
  const router = useRouter();
  const pathname = usePathname();
  // The tab opens at once (user, 2026-12-01): every report came in one answer, so switching is on the page — the
  // address keeps it (?view=) without asking the server again.
  const [view, setViewState] = useState(data.view ?? "dept");
  const setView = (v) => {
    setViewState(v);
    const p = new URLSearchParams(window.location.search);
    if (v === "dept") p.delete("view");
    else p.set("view", v);
    window.history.replaceState(window.history.state, "", `${pathname}${p.size ? `?${p}` : ""}`);
  };
  const measures = VIEW_MEASURES[view] ?? VIEW_MEASURES.dept;
  // The figures shown, several at once (user, 2026-12-01); "All" (2026-11-23) = every figure of the report, one line each.
  const [chosen, setChosen] = useState(null);
  const shownMeasures = chosen ? measures.filter((m) => chosen.includes(m)) : measures;
  const picked = shownMeasures.length ? shownMeasures : measures;
  const allOn = picked.length === measures.length;
  const many = picked.length > 1;
  // From "All", a figure is picked alone (user, 2026-12-01); then each click adds or drops one (one always stays).
  const toggleMeasure = (m) => {
    if (allOn) return setChosen([m]);
    const now = picked;
    const next = now.includes(m) ? now.filter((x) => x !== m) : [...now, m];
    setChosen(next.length ? next : now);
  };
  const [draft, setDraft] = useState(() =>
    Object.fromEntries(MANY.map((k) => [k, k === "year" && !listOf(query, "year").length ? (data.years_picked ?? []).map(String) : listOf(query, k)])),
  );
  const go = (next) => {
    const p = new URLSearchParams();
    p.set("basis", next.basis ?? basis);
    if ((next.view ?? view) !== "dept") p.set("view", next.view ?? view);
    for (const k of MANY) for (const v of next[k] ?? draft[k] ?? []) p.append(`${k}[]`, v);
    router.push(`${pathname}?${p}`, { scroll: false });
  };
  const one = (c, m) => (!c ? "" : m === "value" || m === "yarn" ? usd(c[m]) : n0(c[m]));
  const fmt = (c) =>
    !many ? one(c, picked[0]) : !c ? "" : (
      <>
        {picked.map((m) => <div key={m} className={MEASURE_TONE[m]}>{one(c, m)}</div>)}
      </>
    );
  const legend = (
    <td className="px-2 py-1.5 text-[11px] whitespace-nowrap text-foreground-muted">
      {picked.map((m) => <div key={m}>{t(`report.measure_${m}`)}</div>)}
    </td>
  );
  const all = many;
  const columns = data.columns ?? [];
  const manyYears = (data.years_picked ?? []).length > 1;
  const row = (label, cells, total, cls) => (
    <tr className={cn("border-t border-border", all && "align-top", cls)}>
      <td className="sticky left-0 bg-inherit px-2 py-1.5 whitespace-nowrap">{label}</td>
      {all ? legend : null}
      {columns.map((ym) => <td key={ym} className="px-2 py-1.5 text-right whitespace-nowrap tabular-nums">{fmt(cells?.[ym])}</td>)}
      <td className="px-2 py-1.5 text-right font-bold whitespace-nowrap tabular-nums">{fmt(total)}</td>
    </tr>
  );
  const options = data.options ?? {};
  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <div className="flex flex-wrap gap-1 rounded-lg border border-border bg-surface p-1">
        {(data.views ?? Object.keys(VIEW_MEASURES)).map((v) => (
          <button key={v} type="button" onClick={() => setView(v)} className={cn("rounded px-3 py-1.5 font-semibold", view === v ? "bg-brand text-brand-foreground" : "text-foreground-muted hover:bg-surface-muted")}>
            {t(`report.view_${v}`)}
          </button>
        ))}
      </div>
      <form className="flex flex-wrap items-end gap-3 rounded-lg border border-border bg-surface p-3" onSubmit={(e) => { e.preventDefault(); go({}); }}>
        <label className="flex flex-col gap-1 font-semibold">
          {t("report.basis")}
          <select className="h-8 min-w-32 rounded border border-border bg-surface px-2 font-normal" value={basis} onChange={(e) => go({ basis: e.target.value })}>
            <option value="ldd">{t("report.ldd_date")}</option>
            <option value="rfi">{t("report.rfi_date")}</option>
          </select>
        </label>
        <MultiPick t={t} label={t("report.year")} options={data.years?.length ? data.years : (data.years_picked ?? []).map(String)} value={draft.year} onChange={(v) => setDraft((d) => ({ ...d, year: v }))} />
        {["buyer", "shipment_status", "order_type", "season"].map((k) => (
          <MultiPick key={k} t={t} label={t(`report.${k}`)} options={options[k] ?? []} value={draft[k]} onChange={(v) => setDraft((d) => ({ ...d, [k]: v }))} />
        ))}
        <Button type="submit" size="sm">
          <Search /> {t("sheet.filter")}
        </Button>
        <Button type="button" size="sm" variant="outline" onClick={() => { const empty = Object.fromEntries(MANY.map((k) => [k, []])); setDraft(empty); go(empty); }}>
          <RotateCcw /> {t("sheet.clear")}
        </Button>
        {measures.length > 1 ? (
          <div className="ml-auto flex rounded-md border border-border p-0.5">
            <button type="button" onClick={() => setChosen(null)} aria-pressed={allOn} className={cn("rounded px-3 py-1 font-semibold", allOn ? "bg-brand text-brand-foreground" : "text-foreground-muted")}>
              {t("report.measure_all")}
            </button>
            {measures.map((m) => (
              <button key={m} type="button" onClick={() => toggleMeasure(m)} aria-pressed={picked.includes(m)} className={cn("rounded px-3 py-1 font-semibold", !allOn && picked.includes(m) ? "bg-brand text-brand-foreground" : allOn ? "text-foreground" : "text-foreground-muted")}>
                {t(`report.measure_${m}`)}
              </button>
            ))}
          </div>
        ) : null}
      </form>
      <section className="overflow-x-auto rounded-lg border border-border bg-surface">
        <table className="w-full text-[12px]">
          <thead className="bg-brand text-brand-foreground">
            {manyYears ? (
              <tr>
                <th className="px-2 py-1" colSpan={all ? 2 : 1} />
                {(data.years_picked ?? []).map((y) => <th key={y} colSpan={12} className="border-l border-white/30 px-2 py-1 text-center">{y}</th>)}
                <th className="px-2 py-1" />
              </tr>
            ) : null}
            <tr>
              <th className="px-2 py-2 text-left">{t(`report.row_${view}`)}</th>
              {all ? <th className="px-2 py-2" /> : null}
              {columns.map((ym) => <th key={ym} className="px-2 py-2 text-right">{MONTHS[Number(ym.slice(5, 7)) - 1]}</th>)}
              <th className="px-2 py-2 text-right">{t("report.total")}</th>
            </tr>
          </thead>
          <tbody>
            {data.buyers.length === 0 ? <tr><td colSpan={columns.length + (all ? 3 : 2)} className="px-4 py-8 text-center text-foreground-muted">{t("report.empty")}</td></tr> : null}
            {data.buyers.map((b) => (
              <BuyerRows key={b.buyer || "-"} b={b} groups={b.groups?.[view] ?? []} row={row} blank={t("report.blank")} />
            ))}
            {row(t("report.grand_total"), data.months, data.total, "bg-brand-subtle font-bold")}
          </tbody>
        </table>
      </section>
    </div>
  );
}

function BuyerRows({ b, groups, row, blank }) {
  return (
    <>
      {row(<b>{b.buyer || "—"}</b>, b.months, b.total, "bg-surface-muted/60")}
      {groups.map((d) => (
        <Fragment key={d.name || "-"}>{row(<span className="pl-4">{d.name || blank}</span>, d.months, d.total, "bg-surface")}</Fragment>
      ))}
    </>
  );
}

/** The change log, cell by cell; `ns` names the words (Order Summary's, or Dev Sample's: AnnotechERP 37). */
function AuditLog({ data, query, ns = "ordersummary" }) {
  const t = useT(ns);
  const go = useGo();
  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <Filters
        t={t}
        values={{ from: query.from ?? "", to: query.to ?? "", kind: query.kind ?? "", user: query.user ?? "", q: query.q ?? "" }}
        onApply={go}
        fields={[
          { name: "from", label: t("audit.from"), type: "date" }, { name: "to", label: t("audit.to"), type: "date" },
          { name: "kind", label: t("audit.action"), options: ["CREATE", "EDIT", "DELETE", "RECALC"].map((k) => ({ value: k, label: t(`audit.kind.${k}`) })) },
          { name: "user", label: t("audit.user"), options: data.users },
          { name: "q", label: t("audit.search") },
        ]}
      />
      <section className="rounded-lg border border-border bg-surface">
        <ul className="divide-y divide-border">
          {data.entries.length === 0 ? <li className="px-4 py-8 text-center text-foreground-muted">{t("audit.empty")}</li> : null}
          {data.entries.map((e, i) => (
            <li key={i} className="px-4 py-3">
              <div className="flex flex-wrap items-center gap-2">
                <span className={cn("rounded px-2 py-0.5 text-[11px] font-semibold", e.kind === "DELETE" ? "bg-danger-subtle text-danger" : e.kind === "CREATE" ? "bg-success-subtle text-success" : e.kind === "RECALC" ? "bg-info-subtle text-info" : "bg-warning-subtle text-warning")}>{t(`audit.kind.${e.kind}`)}</span>
                <b>#{e.serial_no}</b>
                <span>{[e.buyer, e.order ?? e.sample].filter(Boolean).join(" · ")}</span>
                <span className="ml-auto text-foreground-muted">{e.by ?? "—"} · {e.at ? new Date(e.at).toLocaleString("en-GB", { timeZone: "Asia/Dhaka", dateStyle: "medium", timeStyle: "short", hourCycle: "h12" }).replace(/\b[ap]m\b/, (x) => x.toUpperCase()) : ""}</span>
              </div>
              {e.cells.length ? (
                <table className="mt-2 w-full max-w-4xl text-[11px]">
                  <tbody>
                    {e.cells.map((c, j) => (
                      <tr key={j} className="border-t border-border/60">
                        <td className="w-1/3 py-1 pr-2 font-medium">{c.column}</td>
                        <td className="w-1/3 py-1 pr-2 text-danger line-through decoration-danger/40">{c.old ?? "—"}</td>
                        <td className="w-1/3 py-1 text-success">{c.new ?? "—"}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              ) : null}
            </li>
          ))}
        </ul>
        {data.page.last > 1 ? (
          <div className="flex justify-end gap-1 border-t border-border px-3 py-2">
            {Array.from({ length: data.page.last }, (_, i) => i + 1).filter((n) => n === 1 || n === data.page.last || Math.abs(n - data.page.current) <= 2).map((n) => (
              <Button key={n} size="sm" variant={n === data.page.current ? "primary" : "outline"} onClick={() => go({ ...query, page: String(n) })}>{n}</Button>
            ))}
          </div>
        ) : null}
      </section>
    </div>
  );
}

export { PendingSummary, BuyerMonthReport, AuditLog };
