"use client";

import { Fragment, useEffect, useState, useTransition } from "react";
import { FileSpreadsheet, Filter, Loader2, Printer, X } from "lucide-react";
import { cn } from "@/lib/utils";
import { Button, buttonVariants } from "@/components/ui/button";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { dateTime12 } from "@/lib/clock";
import { money, pct, th, td } from "./format";

/*
 * Post-Budget → Pre vs Post (AnnotechERP 41 step 5, user 2026-12-07): every
 * head three ways — the Pre-Budget's (as kept when the post-budget was made),
 * the Post-Budget's and what is issued — by budget, contract, buyer or job.
 * One head shows six columns (Pre | Post | Issued | Post − Pre | % | Issued −
 * Post); "all heads" shows each head Pre | Post | Issued. Post − Pre past the
 * chosen ±% shows red, Issued over Post always. A budget (or a job's budget)
 * opens below: head by head, job by job, and Accessories item by item.
 * Excel and PDF / print take the same filters.
 */

const HEADS = ["YARN", "WOVEN", "KNIT", "DYE", "AOP", "EMB", "ACC", "CM"];
const ALL_HEADS = [...HEADS, "TOTAL"];
const KEYS = ["view", "head", "from", "to", "buyer", "q", "pre"];
const LIMIT_KEY = "psb.compare.limit";

const diffPct = (pre, post) => (Math.abs(pre) < 0.005 ? null : ((post - pre) / pre) * 100);
const beyond = (pre, post, limit, hasPre) => {
  if (!hasPre) return false;
  const p = diffPct(pre, post);
  return p === null ? Math.abs(post) >= 0.005 : Math.abs(p) > limit;
};
const overIssued = (issued, post) => issued - post >= 0.005;

function CompareReport({ initial, query, act }) {
  const t = useT("postbudget");
  const toast = useToastManager();
  const [f, setF] = useState(() => ({ view: "budget", head: "TOTAL", from: "", to: "", buyer: "", q: "", pre: "all", ...Object.fromEntries(KEYS.filter((k) => typeof query?.[k] === "string").map((k) => [k, query[k]])) }));
  const [shown, setShown] = useState(f); // the filters the rows were made with (Excel / PDF / headings follow them)
  const [data, setData] = useState(initial);
  const [limit, setLimit] = useState(5);
  const [detail, setDetail] = useState(null);
  const [pending, start] = useTransition();
  const [loadingNo, setLoadingNo] = useState(null);

  useEffect(() => {
    const saved = Number(window.localStorage.getItem(LIMIT_KEY));
    // eslint-disable-next-line react-hooks/set-state-in-effect
    if (saved > 0) setLimit(saved);
  }, []);
  const setLimitKept = (v) => {
    const x = Math.max(0, Number(v) || 0);
    setLimit(x);
    window.localStorage.setItem(LIMIT_KEY, String(x));
  };

  const qsOf = (x) => new URLSearchParams(Object.entries(x).filter(([k, v]) => KEYS.includes(k) && v !== "" && !(k === "view" && v === "budget") && !(k === "head" && v === "TOTAL") && !(k === "pre" && v === "all"))).toString();
  const run = (next) =>
    start(async () => {
      const q = qsOf(next);
      const res = await act("compareReport", q);
      if (res?.status === "success") {
        setData(res.data);
        setShown(next);
        setDetail(null);
        // The filters in the address (a view can be bookmarked), no reload.
        window.history.replaceState(null, "", `${window.location.pathname}${q ? `?${q}` : ""}`);
      } else toast.add({ title: res?.message ?? t("issue.error"), type: "danger" });
    });
  const set = (k) => (e) => {
    const next = { ...f, [k]: e.target.value };
    setF(next);
    if (k === "view" || k === "head" || k === "pre" || k === "buyer") run(next);
  };
  const open = async (no) => {
    if (detail?.budget_no === no) return setDetail(null);
    setLoadingNo(no);
    const res = await act("compareBudget", no);
    setLoadingNo(null);
    if (res?.status === "success") setDetail(res.data);
    else toast.add({ title: res?.message ?? t("issue.error"), type: "danger" });
  };

  const view = shown.view;
  const head = shown.head;
  const all = head === "ALL";
  const heads = all ? ALL_HEADS : [head];
  const lead = { budget: ["budget_no", "pre_budget_no", "contract_no", "buyer", "budget_date"], job: ["budget_no", "contract_no", "job_no", "style"], contract: ["contract_no", "buyer", "budgets"], buyer: ["buyer", "budgets"] }[view];
  const exportQs = qsOf(shown);
  const input = "h-8 rounded border border-border-strong bg-surface px-2 text-[12px]";
  const headName = (h) => t(`cmp.heads.${h}`);

  const leadCell = (r, k) => {
    if (k === "budget_no")
      return (
        <button type="button" className="font-semibold text-brand hover:underline" onClick={(e) => (e.stopPropagation(), open(r.budget_no))}>
          {r.budget_no}
          {loadingNo === r.budget_no ? <Loader2 className="ml-1 inline size-3 animate-spin" /> : null}
        </button>
      );
    if (k === "pre_budget_no") return r.has_pre ? r.pre_budget_no : <span className="rounded bg-[#fef3c7] px-1 text-[10.5px] text-[#92400e]">{t("cmp.no_pre")}</span>;
    if (k === "job_no")
      return (
        <>
          <span className="font-semibold">{r.job_no ?? "—"}</span>
          {r.has_pre && !r.in_pre ? <span className="ml-1 rounded bg-[#e0e7ff] px-1 text-[10px] text-[#3730a3]">{t("cmp.only_post")}</span> : null}
          {!r.in_post ? <span className="ml-1 rounded bg-[#fee2e2] px-1 text-[10px] text-[#991b1b]">{t("cmp.only_pre")}</span> : null}
        </>
      );
    if (k === "contract_no" && view === "contract") return <span className="font-semibold">{r.contract_no}</span>;
    return r[k];
  };

  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <section className="flex flex-wrap items-end gap-3 rounded-lg border border-border bg-surface p-3">
        <label className="flex flex-col gap-1">
          <span className="font-semibold">{t("cmp.view")}</span>
          <select className={input} value={f.view} onChange={set("view")} aria-label={t("cmp.view")}>
            {["budget", "contract", "buyer", "job"].map((v) => (
              <option key={v} value={v}>
                {t(`cmp.views.${v}`)}
              </option>
            ))}
          </select>
        </label>
        <label className="flex flex-col gap-1">
          <span className="font-semibold">{t("cmp.head")}</span>
          <select className={input} value={f.head} onChange={set("head")} aria-label={t("cmp.head")}>
            {ALL_HEADS.map((h) => (
              <option key={h} value={h}>
                {headName(h)}
              </option>
            ))}
            <option value="ALL">{t("cmp.all_heads")}</option>
          </select>
        </label>
        <label className="flex flex-col gap-1">
          <span className="font-semibold">{t("cmp.from")}</span>
          <input type="date" className={input} value={f.from} onChange={set("from")} />
        </label>
        <label className="flex flex-col gap-1">
          <span className="font-semibold">{t("cmp.to")}</span>
          <input type="date" className={input} value={f.to} onChange={set("to")} />
        </label>
        <label className="flex flex-col gap-1">
          <span className="font-semibold">{t("f.buyer")}</span>
          <select className={input} value={f.buyer} onChange={set("buyer")} aria-label={t("f.buyer")}>
            <option value="">{t("cmp.buyer_all")}</option>
            {(data.buyers ?? []).map((b) => (
              <option key={b} value={b}>
                {b}
              </option>
            ))}
          </select>
        </label>
        <label className="flex flex-col gap-1">
          <span className="font-semibold">{t("cmp.pre")}</span>
          <select className={input} value={f.pre} onChange={set("pre")} aria-label={t("cmp.pre")}>
            {["all", "with", "without"].map((v) => (
              <option key={v} value={v}>
                {t(`cmp.pres.${v}`)}
              </option>
            ))}
          </select>
        </label>
        <label className="flex min-w-56 flex-1 flex-col gap-1">
          <span className="font-semibold">&nbsp;</span>
          <input className={input} value={f.q} onChange={set("q")} placeholder={t("cmp.search")} aria-label={t("cmp.search")} onKeyDown={(e) => e.key === "Enter" && run(f)} />
        </label>
        <label className="flex flex-col gap-1" title={t("cmp.limit_hint")}>
          <span className="font-semibold">{t("cmp.limit")}</span>
          <input type="number" min={0} step={1} className={cn(input, "w-20 text-right")} value={limit} onChange={(e) => setLimitKept(e.target.value)} aria-label={t("cmp.limit")} />
        </label>
        <Button type="button" size="sm" onClick={() => run(f)} disabled={pending}>
          {pending ? <Loader2 className="animate-spin" /> : <Filter />} {t("cmp.apply")}
        </Button>
        <a className={buttonVariants({ size: "sm", variant: "outline" })} href={`/api/post-budget/compare-export?format=excel${exportQs ? `&${exportQs}` : ""}`}>
          <FileSpreadsheet /> {t("cmp.excel")}
        </a>
        <a className={buttonVariants({ size: "sm", variant: "outline" })} href={`/api/post-budget/compare-export?format=pdf${exportQs ? `&${exportQs}` : ""}`} target="_blank" rel="noreferrer">
          <Printer /> {t("cmp.pdf")}
        </a>
      </section>

      <section className="rounded-lg border border-border bg-surface p-3">
        <div className="mb-2 flex flex-wrap items-baseline gap-2">
          <h3 className="text-[13px] font-semibold">
            {t("screens.compare")} · {t(`cmp.views.${view}`)} · {all ? t("cmp.all_heads") : headName(head)}
          </h3>
          <span className="text-foreground-muted">({t("cmp.rows", { n: data.rows.length })})</span>
          {view === "budget" || view === "job" ? <span className="ml-auto text-[11px] text-foreground-muted">{t("cmp.click_hint")}</span> : null}
        </div>
        <div className="max-h-[65vh] overflow-auto rounded border border-border">
          <table className="w-full border-collapse text-[11.5px]">
            <thead className="sticky top-0 z-[1]">
              <tr className="bg-[#1e3a5f] text-white">
                {lead.map((k) => (
                  <th key={k} rowSpan={all ? 2 : 1} className={cn(th, k === "budgets" ? "text-right" : "text-left")}>
                    {t(`cmp.cols.${k}`)}
                  </th>
                ))}
                <th rowSpan={all ? 2 : 1} className={`${th} text-right`}>
                  {t("cmp.cols.value_pre")}
                </th>
                <th rowSpan={all ? 2 : 1} className={`${th} text-right`}>
                  {t("cmp.cols.value_post")}
                </th>
                {all
                  ? heads.map((h) => (
                      <th key={h} colSpan={3} className={cn(th, "text-center", h === "TOTAL" && "bg-[#0f2a47]")}>
                        {headName(h)}
                      </th>
                    ))
                  : ["pre", "post", "issued", "diff", "diff_pct", "over"].map((w) => (
                      <th key={w} className={`${th} text-right`}>
                        {t(`cmp.cols.${w}`)}
                      </th>
                    ))}
              </tr>
              {all ? (
                <tr className="bg-[#2b4c74] text-white">
                  {heads.map((h) => (
                    <Fragment key={h}>
                      {["pre", "post", "issued"].map((w) => (
                        <th key={w} className={`${th} text-right text-[10.5px]`}>
                          {t(`cmp.cols.${w}`)}
                        </th>
                      ))}
                    </Fragment>
                  ))}
                </tr>
              ) : null}
            </thead>
            <tbody>
              {data.rows.length === 0 ? (
                <tr>
                  <td colSpan={lead.length + 2 + (all ? heads.length * 3 : 6)} className="px-3 py-8 text-center text-foreground-muted">
                    {t("cmp.empty")}
                  </td>
                </tr>
              ) : (
                data.rows.map((r) => {
                  const clickable = view === "budget" || view === "job";
                  const on = detail && r.budget_no === detail.budget_no;
                  return (
                    <tr key={r.key} className={cn(on ? "bg-brand-subtle" : "odd:bg-white even:bg-[#f8fafc]", clickable && "cursor-pointer hover:bg-brand-subtle")} onClick={clickable ? () => open(r.budget_no) : undefined}>
                      {lead.map((k) => (
                        <td key={k} className={cn(td, k === "budgets" ? "text-right tabular-nums" : "whitespace-nowrap")} title={k === "budgets" ? r.budget_nos?.join(", ") : undefined}>
                          {leadCell(r, k)}
                        </td>
                      ))}
                      <td className={`${td} text-right tabular-nums`}>{r.has_pre ? money(r.value_pre) : "—"}</td>
                      <td className={`${td} text-right tabular-nums`}>{money(r.value_post)}</td>
                      <Figures h={r.h} heads={heads} all={all} hasPre={r.has_pre} limit={limit} />
                    </tr>
                  );
                })
              )}
            </tbody>
            {data.rows.length ? (
              <tfoot className="sticky bottom-0">
                <tr className="bg-[#eef2f7] font-semibold">
                  <td className={`${td} text-right`} colSpan={lead.length}>
                    {t("cmp.total")}
                  </td>
                  <td className={`${td} text-right tabular-nums`}>{money(data.total.value_pre)}</td>
                  <td className={`${td} text-right tabular-nums`}>{money(data.total.value_post)}</td>
                  <Figures h={data.total.h} base={data.total.base} heads={heads} all={all} hasPre={data.total.has_pre} limit={limit} />
                </tr>
              </tfoot>
            ) : null}
          </table>
        </div>
      </section>

      {detail ? <BudgetDetail d={detail} limit={limit} onClose={() => setDetail(null)} t={t} /> : null}
    </div>
  );
}

/**
 * One row's figures: each head six ways, or (all heads) Pre | Post | Issued.
 * `base` (the total row): the same over the budgets with a pre-budget only —
 * Post − Pre comes from it, so a budget typed by hand is no difference.
 */
function Figures({ h, base, heads, all, hasPre, limit }) {
  return heads.map((k) => {
    const x = h[k];
    const b = base ? base[k] : x;
    const red = beyond(b.pre, b.post, limit, hasPre);
    const over = overIssued(x.issued, x.post);
    const p = diffPct(b.pre, b.post);
    const bold = k === "TOTAL" ? "font-semibold" : "";
    if (all) {
      return (
        <Fragment key={k}>
          <td className={cn(td, "text-right tabular-nums text-foreground-muted", bold)}>{hasPre ? money(x.pre) : "—"}</td>
          <td className={cn(td, "text-right tabular-nums", bold, red && "bg-danger/10 text-danger")} title={hasPre && p !== null ? `${p > 0 ? "+" : ""}${p.toFixed(2)}%` : undefined}>
            {money(x.post)}
          </td>
          <td className={cn(td, "text-right tabular-nums", bold, over && "bg-danger/10 text-danger")}>{x.issued ? money(x.issued) : "—"}</td>
        </Fragment>
      );
    }
    return (
      <Fragment key={k}>
        <td className={cn(td, "text-right tabular-nums")}>{hasPre ? money(x.pre) : "—"}</td>
        <td className={cn(td, "text-right font-semibold tabular-nums")}>{money(x.post)}</td>
        <td className={cn(td, "text-right tabular-nums")}>{x.issued ? money(x.issued) : "—"}</td>
        <td className={cn(td, "text-right tabular-nums", red && "bg-danger/10 font-semibold text-danger")}>{hasPre ? money(b.post - b.pre) : "—"}</td>
        <td className={cn(td, "text-right tabular-nums", red && "bg-danger/10 font-semibold text-danger")}>{hasPre && p !== null ? `${p > 0 ? "+" : ""}${pct(p)}` : "—"}</td>
        <td className={cn(td, "text-right tabular-nums", over && "bg-danger/10 font-semibold text-danger")}>{money(x.issued - x.post)}</td>
      </Fragment>
    );
  });
}

/** One budget: head by head, job by job (a head picked), and Accessories item by item. */
function BudgetDetail({ d, limit, onClose, t }) {
  const [tab, setTab] = useState("head");
  const [jobHead, setJobHead] = useState("TOTAL");
  const six = ["pre", "post", "issued", "diff", "diff_pct", "over"];
  const sixHead = six.map((w) => (
    <th key={w} className={`${th} text-right`}>
      {t(`cmp.cols.${w}`)}
    </th>
  ));
  const sixCells = (x) => <Figures h={{ X: x }} heads={["X"]} all={false} hasPre={d.has_pre} limit={limit} />;

  return (
    <section className="rounded-lg border border-brand/40 bg-surface p-3">
      <div className="mb-2 flex flex-wrap items-center gap-2">
        <h3 className="text-[13px] font-semibold">{t("cmp.detail", { no: d.budget_no })}</h3>
        <span className="text-foreground-muted">
          {d.contract_no} · {d.buyer}
        </span>
        {d.has_pre ? (
          <span className="rounded bg-surface-muted px-1.5 py-0.5 text-[11px] text-foreground-muted">{t("cmp.pre_taken", { pre: d.pre_budget_no, at: dateTime12(d.taken_at, { short: true }) })}</span>
        ) : (
          <span className="rounded bg-[#fef3c7] px-1.5 py-0.5 text-[11px] text-[#92400e]">{t("cmp.no_pre")}</span>
        )}
        <div className="ml-auto flex items-center gap-1">
          {["head", "job", "items"].map((k) => (
            <button key={k} type="button" onClick={() => setTab(k)} className={cn("rounded px-2.5 py-1 text-[12px] font-semibold", tab === k ? "bg-brand text-white" : "bg-surface-muted text-foreground hover:bg-brand-subtle")}>
              {t(k === "head" ? "cmp.by_head" : k === "job" ? "cmp.by_job" : "cmp.items")}
            </button>
          ))}
          <Button type="button" size="sm" variant="ghost" onClick={onClose} aria-label={t("cmp.close")}>
            <X />
          </Button>
        </div>
      </div>

      {tab === "head" ? (
        <table className="w-full border-collapse text-[11.5px]">
          <thead>
            <tr className="bg-[#eef2f7]">
              <th className={`${th} text-left`}>{t("cmp.head")}</th>
              {sixHead}
            </tr>
          </thead>
          <tbody>
            {ALL_HEADS.map((h) => (
              <tr key={h} className={h === "TOTAL" ? "bg-[#eef2f7] font-semibold" : "odd:bg-white even:bg-[#f8fafc]"}>
                <td className={`${td} font-semibold`}>{t(`cmp.heads.${h}`)}</td>
                {sixCells(d.h[h])}
              </tr>
            ))}
          </tbody>
        </table>
      ) : null}

      {tab === "job" ? (
        <>
          <label className="mb-2 flex items-center gap-2">
            <span className="font-semibold">{t("cmp.head")}</span>
            <select className="h-8 rounded border border-border-strong bg-surface px-2 text-[12px]" value={jobHead} onChange={(e) => setJobHead(e.target.value)} aria-label={t("cmp.head")}>
              {ALL_HEADS.map((h) => (
                <option key={h} value={h}>
                  {t(`cmp.heads.${h}`)}
                </option>
              ))}
            </select>
          </label>
          <table className="w-full border-collapse text-[11.5px]">
            <thead>
              <tr className="bg-[#eef2f7]">
                <th className={`${th} text-left`}>{t("cmp.cols.job_no")}</th>
                <th className={`${th} text-left`}>{t("cmp.cols.style")}</th>
                {sixHead}
              </tr>
            </thead>
            <tbody>
              {d.jobs.map((j) => (
                <tr key={`${j.job_no}|${j.style}`} className="odd:bg-white even:bg-[#f8fafc]">
                  <td className={`${td} font-semibold whitespace-nowrap`}>
                    {j.job_no ?? "—"}
                    {d.has_pre && !j.in_pre ? <span className="ml-1 rounded bg-[#e0e7ff] px-1 text-[10px] font-normal text-[#3730a3]">{t("cmp.only_post")}</span> : null}
                    {!j.in_post ? <span className="ml-1 rounded bg-[#fee2e2] px-1 text-[10px] font-normal text-[#991b1b]">{t("cmp.only_pre")}</span> : null}
                  </td>
                  <td className={td}>{j.style}</td>
                  {sixCells(j.h[jobHead])}
                </tr>
              ))}
            </tbody>
            <tfoot>
              <tr className="bg-[#eef2f7] font-semibold">
                <td className={`${td} text-right`} colSpan={2}>
                  {t("cmp.total")}
                </td>
                {sixCells(d.h[jobHead])}
              </tr>
            </tfoot>
          </table>
        </>
      ) : null}

      {tab === "items" ? (
        d.items.length === 0 ? (
          <p className="py-6 text-center text-foreground-muted">{t("cmp.no_items")}</p>
        ) : (
          <table className="w-full border-collapse text-[11.5px]">
            <thead>
              <tr className="bg-[#eef2f7]">
                <th className={`${th} text-left`}>{t("cmp.item")}</th>
                {sixHead}
              </tr>
            </thead>
            <tbody>
              {d.items.map((i) => (
                <tr key={i.item} className="odd:bg-white even:bg-[#f8fafc]">
                  <td className={`${td} font-semibold`}>
                    {i.item}
                    {d.has_pre && i.pre === 0 && i.post !== 0 ? <span className="ml-1 rounded bg-[#e0e7ff] px-1 text-[10px] font-normal text-[#3730a3]">{t("cmp.only_post")}</span> : null}
                    {i.post === 0 && i.pre !== 0 ? <span className="ml-1 rounded bg-[#fee2e2] px-1 text-[10px] font-normal text-[#991b1b]">{t("cmp.only_pre")}</span> : null}
                  </td>
                  {sixCells(i)}
                </tr>
              ))}
            </tbody>
            <tfoot>
              <tr className="bg-[#eef2f7] font-semibold">
                <td className={`${td} text-right`}>{t("cmp.total")}</td>
                {sixCells(d.h.ACC)}
              </tr>
            </tfoot>
          </table>
        )
      ) : null}
    </section>
  );
}

export { CompareReport };
