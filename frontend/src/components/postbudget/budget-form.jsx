"use client";

import { Fragment, useEffect, useMemo, useRef, useState, useTransition } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { AlertTriangle, FileUp, GitBranch, Pencil, History, List, Loader2, Lock, LockOpen, PackageCheck, Plus, RefreshCw, Save, Scissors, Trash2, X } from "lucide-react";
import { cn } from "@/lib/utils";
import { Button, buttonVariants } from "@/components/ui/button";
import { Modal } from "@/components/ui/modal";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { dateTime12 } from "@/lib/clock";
import { amount, money, n, pct, th, td } from "./format";
import { ImportDialog } from "./import-dialog";
import { SearchPick } from "./search-pick";
import { AccessoriesEditor } from "./acc-editor";

/*
 * Post-Budget → Budget (AnnotechERP 41, step 1). Pick a contract from Order
 * Summary — its jobs come with their style, Qty (PCS) and FOB Value — or
 * type one that is not there (with its buyer and jobs by hand). Tick the
 * jobs, type each head's USD per job (paste from Excel spreads over the
 * grid; 221713+37525 is added up), and Save: the budget is numbered and is
 * open for issue at once. Accessories come from the Excel import (step 2)
 * and show here as they are. The totals and each head's share of the Value
 * follow as you type; the server works them out again.
 */

let seq = 0;
const nextKey = () => `j${++seq}`;
const asText = (v) => (v === null || v === undefined ? "" : String(v));

/** A job as the grid holds it: the typed text of each cell. */
function jobState(j, manual) {
  return {
    key: nextKey(),
    os_order_id: j.os_order_id ?? null,
    job_no: asText(j.job_no),
    style: asText(j.style),
    qty: asText(j.qty || ""),
    fob_value: asText(j.fob_value || ""),
    heads: Object.fromEntries(manual.map((h) => [h, j.typed ? (j.typed.includes(h) ? asText(j.heads?.[h]) : "") : ""])),
    acc: Number(j.heads?.ACC ?? 0),
    acc_lines: j.acc_lines ?? 0,
    // Step 5b: the pre-budget rows (a style each) this job came from, its styles, and whether its Job No is the
    // pre-budget's (then fixed). Rows given the same Job No become one job when saved.
    pre_keys: j.pre_keys ?? (j.pre_key ? [j.pre_key] : []),
    styles: j.styles ?? (j.style ? [j.style] : []),
    job_locked: Boolean(j.job_locked),
    // A style split over jobs (user, 2026-12-23): { g, root, base } — base = the style's figures when split.
    split: null,
  };
}

const fixed = (v, dp) => {
  const r = Math.round(v * 10 ** dp) / 10 ** dp;
  return String(Object.is(r, -0) ? 0 : r);
};

/**
 * A split style's rows worked out again (user, 2026-12-23: "ভাগ বোতাম, পরিমাণ লিখলে বাকিটা নিজে"): each split row
 * gets the Value and every head in the share its Qty has of the style; the row it was split from keeps the rest, so
 * the style still adds up to what it was.
 */
function recalcSplit(js, g, manual) {
  const group = js.filter((j) => j.split?.g === g);
  const root = group.find((j) => j.split.root);
  if (!root) return js;
  const { base } = root.split;
  const calc = new Map();
  let q = 0;
  let v = 0;
  const hs = Object.fromEntries(manual.map((h) => [h, 0]));
  for (const o of group.filter((j) => !j.split.root)) {
    const oq = amount(o.qty);
    const qn = oq === null || Number.isNaN(oq) ? 0 : oq;
    const f = base.qty > 0 ? qn / base.qty : 0;
    const fv = fixed(base.fob_value * f, 2);
    const heads = Object.fromEntries(manual.map((h) => [h, base.heads[h] === null ? "" : fixed(base.heads[h] * f, 2)]));
    q += qn;
    v += Number(fv);
    manual.forEach((h) => {
      if (base.heads[h] !== null) hs[h] += Number(heads[h]);
    });
    calc.set(o.key, { fob_value: fv, heads });
  }
  calc.set(root.key, {
    qty: fixed(base.qty - q, 3),
    fob_value: fixed(base.fob_value - v, 2),
    heads: Object.fromEntries(manual.map((h) => [h, base.heads[h] === null ? "" : fixed(base.heads[h] - hs[h], 2)])),
  });
  return js.map((j) => (calc.has(j.key) ? { ...j, ...calc.get(j.key) } : j));
}

/**
 * A saved job as grid rows (user, 2026-12-23): a job holding several styles comes back as a row per style, each
 * with its own Qty, Value and heads; its accessories (a job's, from the import) ride on its first row.
 */
function jobRowsOf(j, manual) {
  if (!(j.rows?.length > 1)) return [jobState(j, manual)];
  return j.rows.map((r, i) =>
    jobState(
      {
        ...j,
        style: r.style,
        styles: r.styles,
        pre_keys: r.pre_keys,
        qty: r.qty,
        fob_value: r.fob_value,
        heads: { ...r.heads, ACC: i === 0 ? j.heads?.ACC : 0 },
        typed: manual.filter((h) => r.heads?.[h] !== null && r.heads?.[h] !== undefined),
        acc_lines: i === 0 ? j.acc_lines : 0,
      },
      manual,
    ),
  );
}

function BudgetForm({ meta, budget, missing, preBudgets, canCreate, today, act, startPre = null }) {
  const t = useT("postbudget");
  const router = useRouter();
  const toast = useToastManager();
  const manualHeads = meta.manual;
  const editable = budget ? budget.editable : canCreate;

  const [contract, setContract] = useState(budget?.contract_no ?? "");
  // From an approved Pre-Budget (user, 2026-12-07), or typed by hand (no pre-budget).
  const [preNo, setPreNo] = useState(budget?.pre_budget_no ?? "");
  // The heads each pre-budget row (style) has a value on; the others take none (user, 2026-12-23).
  const [preHeads, setPreHeads] = useState(budget?.pre_heads ?? null);
  const [manual, setManual] = useState(() => Boolean(budget && !budget.pre_budget_no));
  const [buyerLabel, setBuyerLabel] = useState(budget?.buyer ?? "");
  const [buyerId, setBuyerId] = useState(budget?.buyer_id ?? "");
  const [date, setDate] = useState(budget?.budget_date ?? today);
  const [remarks, setRemarks] = useState(budget?.remarks ?? "");
  const [jobs, setJobs] = useState(() => (budget?.jobs ?? []).flatMap((j) => jobRowsOf(j, manualHeads)));
  const [loading, setLoading] = useState(false);
  const [dirty, setDirty] = useState(false);
  const [pending, start] = useTransition();
  const [askDelete, setAskDelete] = useState(false);
  const [askRemove, setAskRemove] = useState(null);
  const [historyOpen, setHistoryOpen] = useState(false);
  const [revisionsOpen, setRevisionsOpen] = useState(false);
  const [closeOpen, setCloseOpen] = useState(false);
  const [accEdit, setAccEdit] = useState(false);
  const [askReopen, setAskReopen] = useState(false);
  const [closeReason, setCloseReason] = useState("");
  const [importOpen, setImportOpen] = useState(false);

  const touch = () => setDirty(true);
  useEffect(() => {
    if (!dirty) return undefined;
    const warn = (e) => {
      e.preventDefault();
      e.returnValue = "";
    };
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [dirty]);

  // A pre-budget picked: its contract, buyer, styles / jobs and each head's USD fill the budget (all changeable).
  const pickPre = async (o) => {
    if (!o) return;
    setLoading(true);
    const res = await act("preBudgetJobs", o.value);
    setLoading(false);
    if (res?.status !== "success") return toast.add({ title: res?.message ?? t("b.error"), type: "danger" });
    const d = res.data;
    setPreNo(d.budget_no);
    setPreHeads(Object.fromEntries(d.jobs.map((j) => [j.pre_key, manualHeads.filter((h) => j.heads[h] !== null)])));
    setContract(d.contract_no ?? "");
    setBuyerId(d.buyer_id ?? "");
    setBuyerLabel(d.buyer ?? "");
    setJobs(d.jobs.map((j) => jobState({ ...j, job_no: j.job_no ?? "", typed: manualHeads.filter((h) => j.heads[h] !== null), heads: j.heads }, manualHeads)));
    touch();
  };
  // ?pre=PB-… (the "Post-Budget to make" list, a notice): that pre-budget picked at once (step 7).
  const started = useRef(false);
  useEffect(() => {
    if (started.current || budget || !startPre) return undefined;
    // After the first paint (and once, even when React runs the effect twice in development).
    const timer = setTimeout(() => {
      if (started.current) return;
      started.current = true;
      const o = (preBudgets ?? []).find((p) => p.budget_no === startPre);
      if (o?.post_budget) toast.add({ title: t("v.pre_budget_used", { pre: o.budget_no, post: o.post_budget }), type: "warning" });
      else if (o) pickPre({ value: o.budget_no });
    }, 0);
    return () => clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  const setStatus = (kind) =>
    start(async () => {
      const res = await act(kind === "close" ? "closeBudget" : "reopenBudget", budget.budget_no, closeReason.trim() || null);
      setCloseOpen(false);
      setAskReopen(false);
      if (res?.status === "success") {
        toast.add({ title: t(kind === "close" ? "cl.closed" : "cl.reopened", { no: budget.budget_no }), type: "success" });
        setCloseReason("");
        router.refresh();
      } else toast.add({ title: Object.values(res?.errors ?? {})[0]?.[0] ?? res?.message ?? t("b.error"), type: "danger" });
    });
  const addJob = () => {
    touch();
    setJobs((js) => [...js, jobState({}, manualHeads)]);
  };
  const removeJob = (key) => {
    touch();
    setJobs((js) => {
      const g = js.find((j) => j.key === key)?.split?.g;
      const left = js.filter((j) => j.key !== key);
      return g ? recalcSplit(left, g, manualHeads) : left;
    });
    setAskRemove(null);
  };
  const setCell = (key, field, value) => {
    touch();
    setJobs((js) => {
      const next = js.map((j) => (j.key !== key ? j : field.startsWith("h:") ? { ...j, heads: { ...j.heads, [field.slice(2)]: value } } : { ...j, [field]: value }));
      const g = field === "qty" ? next.find((j) => j.key === key)?.split?.g : null;
      return g ? recalcSplit(next, g, manualHeads) : next;
    });
  };
  // Split a style to another job: a row of the same style (and its pre-budget row) under the last of its split; type its Job No and Qty.
  const splitRow = (key) => {
    touch();
    setJobs((js) => {
      const at = js.findIndex((j) => j.key === key);
      const row = js[at];
      let out = js;
      let g = row.split?.g;
      if (!g) {
        g = nextKey();
        const num = (v) => {
          const x = amount(v);
          return x === null || Number.isNaN(x) ? 0 : x;
        };
        const base = { qty: num(row.qty), fob_value: num(row.fob_value), heads: Object.fromEntries(manualHeads.map((h) => [h, row.heads[h] === "" ? null : num(row.heads[h])])) };
        out = js.map((j) => (j.key === key ? { ...j, split: { g, root: true, base } } : j));
      }
      const last = out.reduce((a, j, i) => (j.split?.g === g ? i : a), at);
      const fresh = {
        ...jobState({ style: row.style, styles: row.styles, pre_keys: row.pre_keys }, manualHeads),
        split: { g, root: false },
      };
      return recalcSplit([...out.slice(0, last + 1), fresh, ...out.slice(last + 1)], g, manualHeads);
    });
  };

  // Excel paste: a block of cells spreads right over the amount columns and down over the jobs.
  const COLS = ["qty", "fob_value", ...manualHeads.map((h) => `h:${h}`)];
  const paste = (e, rowIndex, col) => {
    const text = e.clipboardData.getData("text/plain");
    if (!/[\t\n]/.test(text.trim())) return;
    e.preventDefault();
    const grid = text.replace(/\r/g, "").replace(/\n$/, "").split("\n").map((l) => l.split("\t"));
    const start0 = COLS.indexOf(col);
    touch();
    setJobs((js) =>
      js.map((j, r) => {
        const line = grid[r - rowIndex];
        if (r < rowIndex || !line) return j;
        const next = { ...j, heads: { ...j.heads } };
        line.forEach((cell, c) => {
          const f = COLS[start0 + c];
          if (!f) return;
          const v = cell.trim();
          if (f.startsWith("h:")) next.heads[f.slice(2)] = v;
          else next[f] = v;
        });
        return next;
      }),
    );
  };

  // Figures as typed.
  const rows = jobs.map((j) => {
    const heads = Object.fromEntries(manualHeads.map((h) => [h, amount(j.heads[h])]));
    const headsCost = manualHeads.reduce((a, h) => a + (heads[h] || 0), 0);
    const cost = headsCost + j.acc; // Total Cost: every head, CM in it (user, 2026-12-07)
    const value = amount(j.fob_value) || 0;
    const sum = cost;
    // MATCHED (user, 2026-12-06): the Total Cost against the job's Value.
    return { ...j, num: { qty: amount(j.qty), fob_value: amount(j.fob_value), heads, headsCost, cost, matchedPct: value > 0 ? (sum / value) * 100 : null, matched: Math.abs(value - sum) < 1 } };
  });
  // Rows sharing a Job No: one job when saved (user, 2026-12-07 — one job holds several styles).
  const sameJob = rows.reduce((m, r) => {
    const k = r.job_no.trim().toUpperCase();
    if (k) m[k] = [...(m[k] ?? []), r];
    return m;
  }, {});
  // Rows of one style on several jobs (a split): the style's total under each.
  const sameStyle = rows.reduce((m, r) => {
    const k = r.pre_keys[0] ?? (r.style.trim() ? `T:${r.style.trim().toUpperCase()}` : "");
    if (k) m[k] = [...(m[k] ?? []), r];
    return m;
  }, {});
  const styleKey = (r) => r.pre_keys[0] ?? (r.style.trim() ? `T:${r.style.trim().toUpperCase()}` : "");
  const negative = rows.findIndex((r) => r.num.qty < 0 || r.num.fob_value < 0 || manualHeads.some((h) => r.num.heads[h] < 0));
  const noJob = rows.some((r) => !r.job_no.trim());
  // A head the row's pre-budget style has nothing on: locked (blank) — one typed before is shown red, to be cleared.
  const headOpen = (r, h) => manual || !preHeads || !r.pre_keys.length || r.pre_keys.some((k) => preHeads[k]?.includes(h));
  const shut = rows.findIndex((r) => manualHeads.some((h) => !headOpen(r, h) && r.num.heads[h] !== null && !Number.isNaN(r.num.heads[h]) && Math.abs(r.num.heads[h]) >= 0.005));
  const bad = rows.some((r) => Number.isNaN(r.num.qty) || Number.isNaN(r.num.fob_value) || manualHeads.some((h) => Number.isNaN(r.num.heads[h])));
  const totals = useMemo(() => {
    const sum = (f) => rows.reduce((a, r) => a + (Number.isNaN(f(r)) ? 0 : f(r) || 0), 0);
    const tt = { qty: sum((r) => r.num.qty), fob_value: sum((r) => r.num.fob_value), ACC: sum((r) => r.acc) };
    for (const h of manualHeads) tt[h] = sum((r) => r.num.heads[h]);
    tt.total_cost = manualHeads.reduce((a, h) => a + tt[h], 0) + tt.ACC; // CM in it
    tt.gap = tt.fob_value - tt.total_cost; // the Value not shared out (+) or shared out twice (−)
    tt.matched = Math.abs(tt.gap) < 1;
    return tt;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [jobs]);
  const share = (v) => (totals.fob_value > 0 ? (v / totals.fob_value) * 100 : null);

  const save = () => {
    if (!budget && !manual && !preNo) return toast.add({ title: t("b.pick_pre_first"), type: "danger" });
    if (!contract.trim()) return toast.add({ title: t("f.contract_no"), type: "danger" });
    if (!jobs.length) return toast.add({ title: t("b.jobs_title"), type: "danger" });
    if (bad) return toast.add({ title: t("b.heads_hint"), type: "danger" });
    if (negative >= 0) return toast.add({ title: t("b.negative", { n: negative + 1 }), type: "danger" });
    if (shut >= 0) return toast.add({ title: t("b.head_shut", { n: shut + 1 }), type: "danger" });
    if (noJob) return toast.add({ title: t("b.job_needed"), type: "danger" });
    const body = {
      contract_no: contract.trim(),
      buyer_id: buyerId || null,
      ...(!budget && !manual && preNo ? { pre_budget_no: preNo } : {}),
      budget_date: date,
      remarks: remarks.trim() || null,
      jobs: rows.map((r) => ({
        os_order_id: r.os_order_id,
        job_no: r.job_no.trim(),
        style: r.style.trim() || null,
        pre_keys: r.pre_keys,
        styles: r.pre_keys.length ? r.styles : [r.style.trim()].filter(Boolean),
        qty: r.num.qty ?? 0,
        fob_value: r.num.fob_value ?? 0,
        heads: Object.fromEntries(manualHeads.map((h) => [h, r.num.heads[h]])),
      })),
      ...(budget ? { version: budget.version } : {}),
    };
    start(async () => {
      const res = budget ? await act("saveBudget", budget.budget_no, body) : await act("createBudget", body);
      if (res?.status === "success") {
        setDirty(false);
        // Saved all the same; a gap is only told (user, 2026-12-06: partial and extra issues happen).
        if (!totals.matched) toast.add({ title: t("f.matched_bad", { gap: money(totals.gap) }), type: "warning" });
        // Saved: back to the Budget list (user, 2026-12-23).
        toast.add({ title: budget ? `${t("b.saved")} · ${budget.budget_no}` : t("b.created", { no: res.data.budget_no }), type: "success" });
        router.push("/post-budget/budget-list");
      } else toast.add({ title: Object.values(res?.errors ?? {})[0]?.[0] ?? res?.message ?? t("b.error"), type: "danger" });
    });
  };
  const destroy = () =>
    start(async () => {
      const res = await act("deleteBudget", budget.budget_no);
      setAskDelete(false);
      if (res?.status === "success") {
        setDirty(false);
        toast.add({ title: t("b.deleted", { no: budget.budget_no }), type: "success" });
        router.push("/post-budget/budget-list");
      } else toast.add({ title: res?.message ?? t("b.error"), type: "danger" });
    });

  if (missing) {
    return (
      <section className="rounded-lg border border-border bg-surface p-6 text-center text-[13px] text-foreground-muted">
        404 ·{" "}
        <Link href="/post-budget/budget-list" className="text-brand hover:underline">
          {t("b.back")}
        </Link>
      </section>
    );
  }

  const buyerName = meta.buyers.find((b) => b.id === buyerId)?.name ?? (buyerLabel || budget?.buyer || "");
  const preOptions = (preBudgets ?? []).map((o) => ({
    value: o.budget_no,
    label: o.post_budget ? `${o.budget_no} ✓` : o.budget_no,
    hint: [o.buyer, o.contract_no, t("b.styles_n", { n: o.styles }), o.post_budget ? t("b.pre_used", { no: o.post_budget }) : null].filter(Boolean).join(" · "),
  }));
  const input = "h-8 rounded border border-border-strong bg-surface px-2 text-[12px] disabled:bg-surface-muted";
  // A cell to type in shows its box (user, 2026-12-23: borderless cells were confusing); a read-only one does not.
  const cell = "h-7 w-full min-w-20 rounded border border-[#cbd5e1] bg-white px-1 text-right tabular-nums shadow-[inset_0_1px_1px_rgba(15,23,42,0.04)] hover:border-[#94a3b8] focus:border-brand focus:ring-1 focus:ring-brand/30 focus:outline-none disabled:border-transparent disabled:bg-transparent disabled:shadow-none";

  return (
    <div className="flex flex-col gap-3 pb-16 text-[12px]">
      {/* Header: the budget, its contract, buyer, date and remarks. */}
      <section className="rounded-lg border border-border bg-surface p-3">
        <div className="mb-3 flex flex-wrap items-center gap-2">
          <h2 className="text-[15px] font-semibold">{budget ? budget.budget_no : t("b.new")}</h2>
          {budget ? <span className={cn("rounded-full px-2 py-0.5 text-[11px] font-semibold", budget.status === "OPEN" ? "bg-[#dcfce7] text-[#166534]" : "bg-[#e5e7eb] text-[#374151]")}>{t(`status.${budget.status}`)}</span> : null}
          {budget ? <span className="text-foreground-muted">{t("b.by", { name: budget.updated_by ?? budget.created_by ?? "—", when: dateTime12(budget.updated_at) })}</span> : null}
          <span className="ml-auto flex flex-wrap gap-2">
            <Link href="/post-budget/budget-list" className={buttonVariants({ size: "sm", variant: "outline" })}>
              <List /> {t("b.back")}
            </Link>
            {budget?.can_issue ? (
              <Link href={`/post-budget/issue?contract=${encodeURIComponent(budget.contract_no)}`} className={buttonVariants({ size: "sm" })}>
                <PackageCheck /> {t("issue.open_issue")}
              </Link>
            ) : null}
            {budget ? (
              <Button type="button" size="sm" variant="outline" onClick={() => setHistoryOpen(true)}>
                <History /> {t("b.history")}
              </Button>
            ) : null}
            {budget?.revisions ? (
              <Button type="button" size="sm" variant="outline" onClick={() => setRevisionsOpen(true)}>
                <GitBranch /> {t("rv.history", { n: budget.revisions })}
              </Button>
            ) : null}
            {budget?.can_close ? (
              <Button type="button" size="sm" variant="outline" onClick={() => setCloseOpen(true)}>
                <Lock /> {t("cl.close")}
              </Button>
            ) : null}
            {budget?.can_reopen ? (
              <Button type="button" size="sm" variant="outline" onClick={() => setAskReopen(true)}>
                <LockOpen /> {t("cl.reopen")}
              </Button>
            ) : null}
            {budget?.deletable ? (
              <Button type="button" size="sm" variant="outline" className="text-danger" onClick={() => setAskDelete(true)}>
                <Trash2 /> {t("b.delete")}
              </Button>
            ) : null}
          </span>
        </div>
        {!editable && budget ? <p className="mb-2 rounded bg-surface-muted px-2 py-1 text-foreground-muted">{t("b.readonly")}</p> : null}
        {/* Step 6: the pre-budget revised — issue held; once its revision is approved, revise this budget. */}
        {budget?.pre_revision ? (
          <div className={cn("mb-2 flex flex-wrap items-center gap-2 rounded border px-3 py-2", budget.pre_revision.state === "ready" ? "border-[#f59e0b] bg-[#fffbeb] text-[#92400e]" : "border-[#fcd34d] bg-[#fefce8] text-[#854d0e]")}>
            <AlertTriangle className="size-4 shrink-0" />
            <span>{budget.pre_revision.state === "ready" ? t("rv.ready", { pre: budget.pre_revision.pre_no }) : t("rv.revising", { pre: budget.pre_revision.pre_no, status: budget.pre_revision.pre_status })}</span>
            {budget.pre_revision.state === "ready" && editable ? (
              <Link href={`/post-budget/revise?budget=${encodeURIComponent(budget.budget_no)}`} className={cn(buttonVariants({ size: "sm" }), "ml-auto")}>
                <RefreshCw /> {t("rv.go")}
              </Link>
            ) : null}
          </div>
        ) : null}
        <div className="grid gap-3 md:grid-cols-[minmax(16rem,2fr)_minmax(10rem,1fr)_minmax(10rem,1fr)_10rem_minmax(12rem,2fr)]">
          <div className="flex flex-col gap-1">
            <span className="font-semibold">{t("b.pick_pre")}</span>
            {budget ? (
              <div className="flex h-8 items-center gap-2">
                {budget.pre_budget_no ? <span className="rounded-full bg-brand-subtle px-2 py-0.5 font-semibold text-brand">{t("b.from_pre", { no: budget.pre_budget_no })}</span> : <span className="text-foreground-muted">{t("b.not_from_pre")}</span>}
              </div>
            ) : manual ? (
              <div className="flex h-8 items-center text-foreground-muted">{t("b.not_from_pre")}</div>
            ) : (
              <div className="flex items-center gap-2">
                <SearchPick
                  className="flex-1"
                  options={preOptions}
                  value={preNo}
                  onChange={(o) => {
                    const pick = preBudgets.find((p) => p.budget_no === o?.value);
                    if (pick?.post_budget) return toast.add({ title: t("v.pre_budget_used", { pre: pick.budget_no, post: pick.post_budget }), type: "danger" });
                    pickPre(o);
                  }}
                  placeholder={t("b.pre_placeholder")}
                  empty={t("b.no_pre")}
                  disabled={!editable || loading}
                  ariaLabel={t("b.pick_pre")}
                />
                {loading ? <Loader2 className="size-4 animate-spin text-foreground-muted" /> : null}
              </div>
            )}
            {editable && !budget ? (
              <label className="flex items-center gap-1.5 text-[11.5px] text-foreground-muted">
                <input
                  type="checkbox"
                  checked={manual}
                  onChange={(e) => {
                    setManual(e.target.checked);
                    if (e.target.checked) {
                      setPreNo("");
                      setJobs((js) => js.map((j) => ({ ...j, os_order_id: null })));
                    }
                    touch();
                  }}
                />
                {t("b.manual")}
              </label>
            ) : null}
          </div>
          <label className="flex flex-col gap-1">
            <span className="font-semibold">{t("f.contract_no")}</span>
            <input className={input} value={contract} disabled={!editable} onChange={(e) => (setContract(e.target.value), touch())} maxLength={120} aria-label={t("f.contract_no")} />
          </label>
          <label className="flex flex-col gap-1">
            <span className="font-semibold">{t("f.buyer")}</span>
            {manual ? (
              <select className={input} value={buyerId} disabled={!editable} onChange={(e) => (setBuyerId(e.target.value), touch())}>
                <option value="">{t("b.buyer_pick")}</option>
                {meta.buyers.map((b) => (
                  <option key={b.id} value={b.id}>
                    {b.name}
                  </option>
                ))}
              </select>
            ) : (
              <input className={input} value={buyerName} disabled readOnly />
            )}
          </label>
          <label className="flex flex-col gap-1">
            <span className="font-semibold">{t("f.budget_date")}</span>
            <input type="date" className={input} value={date} disabled={!editable} onChange={(e) => (setDate(e.target.value), touch())} />
          </label>
          <label className="flex flex-col gap-1">
            <span className="font-semibold">{t("f.remarks")}</span>
            <input className={input} value={remarks} disabled={!editable} maxLength={1000} onChange={(e) => (setRemarks(e.target.value), touch())} />
          </label>
        </div>
      </section>

      {/* The heads' USD per job. */}
      <section className="rounded-lg border border-border bg-surface p-3">
        <div className="mb-2 flex flex-wrap items-center gap-2">
          <h3 className="text-[13px] font-semibold">{t("b.heads_title")}</h3>
          <span className="text-foreground-muted">{t("b.heads_hint")}</span>
          {editable ? (
            <Button type="button" size="sm" variant="outline" className="ml-auto" onClick={addJob}>
              <Plus /> {t("b.add_job")}
            </Button>
          ) : null}
        </div>
        <div className="overflow-x-auto">
          <table className="w-full border-collapse text-[11.5px]">
            <thead>
              <tr className="bg-[#1e3a5f] text-white">
                <th className={`${th} text-center`}>SL</th>
                <th className={`${th} text-left`}>{t("f.job_no")}</th>
                <th className={`${th} text-left`}>{t("f.style")}</th>
                <th className={`${th} text-right`}>{t("f.qty")}</th>
                <th className={`${th} text-right`}>{t("f.fob_value")}</th>
                {manualHeads.map((h) => (
                  <th key={h} className={`${th} text-right`}>
                    {t(`heads.${h}`)}
                  </th>
                ))}
                <th className={`${th} text-right`} title={t("b.acc_note")}>
                  {t("heads.ACC")}
                </th>
                <th className={`${th} text-right`}>{t("f.total_cost")}</th>
                <th className={`${th} text-right`}>{t("f.matched")}</th>
                {editable ? <th className={`${th} w-14`} /> : null}
              </tr>
            </thead>
            <tbody>
              {rows.length === 0 ? (
                <tr>
                  <td colSpan={manualHeads.length + 9} className="px-3 py-6 text-center text-foreground-muted">
                    {manual ? t("b.add_job") : t("b.pre_first")}
                  </td>
                </tr>
              ) : (
                rows.map((r, i) => {
                  const typed = !r.os_order_id;
                  const jobOpen = typed && !r.job_locked;
                  const styleOpen = typed && !r.pre_keys.length; // a pre-budget's style stays as it came
                  const mates = sameJob[r.job_no.trim().toUpperCase()] ?? [];
                  // A job of several styles (user, 2026-12-23): a row per style with its own figures, the job's total under its last
                  // style; accessories (a job's) and MATCHED are on the total.
                  const multi = mates.length > 1;
                  const lastOfJob = multi && mates[mates.length - 1].key === r.key;
                  const jobSum = (f) => mates.reduce((a, m) => a + (Number.isNaN(f(m)) ? 0 : f(m) || 0), 0);
                  const jobValue = lastOfJob ? jobSum((m) => m.num.fob_value) : 0;
                  const jobCost = lastOfJob ? jobSum((m) => m.num.cost) : 0;
                  const numCell = (field, value, parsed) => {
                    // A head the pre-budget has nothing on for this style: locked while blank; one typed before shows red.
                    const locked = field.startsWith("h:") && !headOpen(r, field.slice(2));
                    const stray = locked && value !== "";
                    return (
                    <td className={cn(td, "p-0", locked && !stray && editable && "bg-[repeating-linear-gradient(135deg,#f1f5f9_0_6px,#e2e8f0_6px_7px)]")} title={locked ? t("b.head_locked") : undefined}>
                      <input
                        className={cn(cell, (Number.isNaN(parsed) || stray) && "border-danger bg-danger/10", locked && !stray && "cursor-not-allowed")}
                        value={value}
                        disabled={!editable || (locked && !stray)}
                        inputMode="decimal"
                        onChange={(e) => setCell(r.key, field, e.target.value)}
                        onPaste={(e) => paste(e, i, field)}
                        title={/[+*/()]/.test(value) && !Number.isNaN(parsed) && parsed !== null ? `= ${n(parsed, 2)}` : undefined}
                        aria-label={`${r.job_no} ${field}`}
                      />
                    </td>
                    );
                  };
                  return (
                    <Fragment key={r.key}>
                    <tr className={multi ? "bg-white" : "odd:bg-white even:bg-[#f8fafc]"}>
                      <td className={`${td} text-center tabular-nums`}>{i + 1}</td>
                      <td className={`${td} ${jobOpen ? "p-0" : "font-semibold"}`} title={r.job_locked ? t("b.job_from_pre") : undefined}>
                        {jobOpen ? (
                          <input
                            className={cn(cell, "min-w-28 text-left font-semibold", editable && !r.job_no.trim() && "border-danger bg-danger/5")}
                            value={r.job_no}
                            disabled={!editable}
                            maxLength={60}
                            placeholder={t("b.type_job")}
                            onChange={(e) => setCell(r.key, "job_no", e.target.value)}
                            aria-label={`${t("f.job_no")} ${r.style}`}
                          />
                        ) : (
                          r.job_no
                        )}
                        {mates.length > 1 ? (
                          <span className="block px-1 pb-0.5 text-[10.5px] font-normal text-brand" title={mates.map((m) => m.style).join(", ")}>
                            {t("b.merge_into", { n: mates.length, job: r.job_no.trim() })}
                          </span>
                        ) : null}
                      </td>
                      <td className={`${td} min-w-36 ${styleOpen ? "p-0" : ""}`}>
                        {styleOpen ? <input className={cn(cell, "min-w-44 text-left")} value={r.style} disabled={!editable} maxLength={255} onChange={(e) => setCell(r.key, "style", e.target.value)} aria-label={t("f.style")} /> : r.style}
                        {(() => {
                          const sib = sameStyle[styleKey(r)] ?? [];
                          if (sib.length < 2 || new Set(sib.map((x) => x.job_no.trim().toUpperCase())).size < 2) return null;
                          const q = sib.reduce((a, x) => a + (Number.isNaN(x.num.qty) ? 0 : x.num.qty || 0), 0);
                          return <span className={cn("block pb-0.5 text-[10.5px] font-normal text-[#b45309]", styleOpen && "px-1")}>{t("b.split_hint", { n: sib.length, qty: n(q) })}</span>;
                        })()}
                      </td>
                      {numCell("qty", r.qty, r.num.qty)}
                      {numCell("fob_value", r.fob_value, r.num.fob_value)}
                      {manualHeads.map((h) => (
                        <Fragment key={h}>{numCell(`h:${h}`, r.heads[h], r.num.heads[h])}</Fragment>
                      ))}
                      <td className={`${td} text-right text-foreground-muted tabular-nums`} title={multi ? t("b.acc_per_job") : t("b.acc_note")}>
                        {!multi && r.acc ? money(r.acc) : "—"}
                      </td>
                      <td className={`${td} text-right font-semibold tabular-nums`}>{money(multi ? r.num.headsCost : r.num.cost)}</td>
                      <td className={cn(td, "text-right font-semibold tabular-nums", multi || r.num.matchedPct === null ? "text-foreground-subtle" : r.num.matched ? "text-[#166534]" : "bg-danger/10 text-danger")}>
                        {multi || r.num.matchedPct === null ? "—" : pct(r.num.matchedPct)}
                      </td>
                      {editable ? (
                        <td className={`${td} whitespace-nowrap text-center`}>
                          {r.style.trim() ? (
                            <button type="button" className="mr-1 text-foreground-muted hover:text-brand" onClick={() => splitRow(r.key)} title={t("b.split")} aria-label={`${t("b.split")} ${r.style}`}>
                              <Scissors className="size-4" />
                            </button>
                          ) : null}
                          <button type="button" className="text-foreground-muted hover:text-danger" onClick={() => (Object.values(r.heads).some((v) => v !== "") || r.acc_lines ? setAskRemove(r.key) : removeJob(r.key))} title={t("b.remove_job")} aria-label={t("b.remove_job")}>
                            <X className="size-4" />
                          </button>
                        </td>
                      ) : null}
                    </tr>
                    {lastOfJob ? (
                      <tr className="bg-[#eef2ff] font-semibold">
                        <td className={`${td} text-right`} colSpan={3}>
                          {t("b.job_total", { job: r.job_no.trim(), n: mates.length })}
                        </td>
                        <td className={`${td} text-right tabular-nums`}>{n(jobSum((m) => m.num.qty))}</td>
                        <td className={`${td} text-right tabular-nums`}>{money(jobValue)}</td>
                        {manualHeads.map((h) => (
                          <td key={h} className={`${td} text-right tabular-nums`}>
                            {money(jobSum((m) => m.num.heads[h]))}
                          </td>
                        ))}
                        <td className={`${td} text-right tabular-nums`} title={t("b.acc_note")}>
                          {jobSum((m) => m.acc) ? money(jobSum((m) => m.acc)) : "—"}
                        </td>
                        <td className={`${td} text-right tabular-nums`}>{money(jobCost)}</td>
                        <td className={cn(td, "text-right tabular-nums", jobValue <= 0 ? "text-foreground-subtle" : Math.abs(jobValue - jobCost) < 1 ? "text-[#166534]" : "bg-danger/10 text-danger")}>
                          {jobValue > 0 ? pct((jobCost / jobValue) * 100) : "—"}
                        </td>
                        {editable ? <td className={td} /> : null}
                      </tr>
                    ) : null}
                    </Fragment>
                  );
                })
              )}
            </tbody>
            {rows.length ? (
              <tfoot>
                <tr className="bg-[#eef2f7] font-semibold">
                  <td className={`${td} text-right`} colSpan={3}>
                    {t("b.total")}
                  </td>
                  <td className={`${td} text-right tabular-nums`}>{n(totals.qty)}</td>
                  <td className={`${td} text-right tabular-nums`}>{money(totals.fob_value)}</td>
                  {manualHeads.map((h) => (
                    <td key={h} className={`${td} text-right tabular-nums`}>
                      {money(totals[h])}
                    </td>
                  ))}
                  <td className={`${td} text-right tabular-nums`}>{money(totals.ACC)}</td>
                  <td className={`${td} text-right tabular-nums`}>{money(totals.total_cost)}</td>
                  <td className={cn(td, "text-right tabular-nums", totals.matched ? "text-[#166534]" : "bg-danger/10 text-danger")}>{pct(share(totals.total_cost))}</td>
                  {editable ? <td className={td} /> : null}
                </tr>
                <tr className="bg-[#f8fafc] text-foreground-muted">
                  <td className={`${td} text-right`} colSpan={5}>
                    {t("b.pct")}
                  </td>
                  {manualHeads.map((h) => (
                    <td key={h} className={`${td} text-right tabular-nums`}>
                      {pct(share(totals[h]))}
                    </td>
                  ))}
                  <td className={`${td} text-right tabular-nums`}>{pct(share(totals.ACC))}</td>
                  <td className={`${td} text-right tabular-nums`}>{pct(share(totals.total_cost))}</td>
                  <td className={td} />
                  {editable ? <td className={td} /> : null}
                </tr>
              </tfoot>
            ) : null}
          </table>
        </div>

        {/* The Statement's last figures: CM, the Total Cost with CM in it, and MATCHED — the Total Cost against the Value. */}
        {rows.length ? (
          <div className="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
            <Figure label={t("f.fob_value")} value={money(totals.fob_value)} />
            <Figure label={t("heads.CM")} value={money(totals.CM)} sub={pct(share(totals.CM))} />
            <Figure label={t("f.total_cost")} value={money(totals.total_cost)} sub={pct(share(totals.total_cost))} />
            <Figure
              label={t("f.matched")}
              value={pct(share(totals.total_cost))}
              sub={totals.matched ? t("f.matched_ok") : `${totals.gap > 0 ? t("f.gap") : t("f.over")}: ${money(Math.abs(totals.gap))}`}
              warn={!totals.matched}
              ok={totals.matched && totals.fob_value > 0}
            />
          </div>
        ) : null}
      </section>

      {/* The accessories lines (from the cost sheet import), with what is issued and left. */}
      {budget && accEdit ? <AccessoriesEditor budget={budget} act={act} t={t} onClose={() => setAccEdit(false)} /> : null}
      {budget && !accEdit ? <AccessoriesPanel budget={budget} t={t} act={act} canImport={budget.importable} canEdit={budget.can_edit_acc} dirty={dirty} onImport={() => setImportOpen(true)} onEdit={() => setAccEdit(true)} /> : null}

      {editable ? (
        <div className="sticky bottom-0 z-10 flex items-center justify-end gap-3 rounded-lg border border-border bg-surface/95 px-3 py-2 shadow-sm backdrop-blur">
          {dirty ? <span className="text-[#b45309]">{t("b.unsaved")}</span> : null}
          <Button type="button" onClick={save} disabled={pending}>
            {pending ? <Loader2 className="animate-spin" /> : <Save />} {pending ? t("b.saving") : budget ? t("b.save") : t("b.create")}
          </Button>
        </div>
      ) : null}

      <ConfirmDialog open={askDelete} onOpenChange={setAskDelete} title={t("b.confirm_delete", { no: budget?.budget_no ?? "" })} description={t("b.confirm_delete_text")} confirmLabel={t("b.delete")} loading={pending} onConfirm={destroy} />
      <ConfirmDialog
        open={askRemove !== null}
        onOpenChange={(o) => !o && setAskRemove(null)}
        title={t("b.confirm_remove", { job: jobs.find((j) => j.key === askRemove)?.job_no ?? "" })}
        confirmLabel={t("b.remove_job")}
        onConfirm={() => removeJob(askRemove)}
      />
      {budget?.importable ? <ImportDialog open={importOpen} onOpenChange={setImportOpen} budget={budget} act={act} /> : null}
      {budget ? <HistoryModal open={historyOpen} onOpenChange={setHistoryOpen} budgetNo={budget.budget_no} act={act} t={t} /> : null}
      {budget?.can_close ? (
        <Modal open={closeOpen} onOpenChange={setCloseOpen} title={t("cl.close_title", { no: budget.budget_no })}>
          <p className="mb-2 text-[12px] text-foreground-muted">{t("cl.close_text", { left: money(totals.total_cost - (budget.totals?.issued ?? 0)) })}</p>
          <label className="flex flex-col gap-1 text-[12px]">
            <span className="font-semibold">{t("cl.reason")}</span>
            <textarea className="min-h-16 rounded border border-border-strong p-2" value={closeReason} maxLength={500} onChange={(e) => setCloseReason(e.target.value)} />
          </label>
          <div className="mt-3 flex justify-end">
            <Button type="button" disabled={pending} onClick={() => setStatus("close")}>
              {pending ? <Loader2 className="animate-spin" /> : <Lock />} {t("cl.close")}
            </Button>
          </div>
        </Modal>
      ) : null}
      {budget?.can_reopen ? <ConfirmDialog open={askReopen} onOpenChange={setAskReopen} title={t("cl.reopen_title", { no: budget.budget_no })} description={t("cl.reopen_text")} confirmLabel={t("cl.reopen")} loading={pending} onConfirm={() => setStatus("reopen")} /> : null}
      {budget?.revisions ? <RevisionsModal open={revisionsOpen} onOpenChange={setRevisionsOpen} budgetNo={budget.budget_no} act={act} t={t} /> : null}
    </div>
  );
}

/** The budget's accessories lines, job by job: budget, issued (PI amounts so far) and balance. */
function AccessoriesPanel({ budget, t, act, canImport, canEdit, dirty, onImport, onEdit }) {
  const router = useRouter();
  const toast = useToastManager();
  const [pending, start] = useTransition();
  const [shut, setShut] = useState(() => new Set());
  const [ask, setAsk] = useState(null); // {job: job no | null (all)}
  const groups = budget.accessories ?? [];
  const sum = (lines, k) => lines.reduce((a, l) => a + Number(l[k] ?? 0), 0);
  const all = groups.flatMap((g) => g.lines);
  // Delete the accessories (user, 2026-12-23): a job's or all, with the issues the import brought.
  const clear = () =>
    start(async () => {
      const res = await act("clearAccessories", budget.budget_no, { version: budget.version, job_no: ask?.job ?? null });
      setAsk(null);
      if (res?.status === "success") {
        toast.add({ title: t("acc.deleted", { lines: res.data.lines, usd: n(res.data.usd, 2) }), type: "success" });
        if (res.data.kept?.length) toast.add({ title: t("acc.kept", { list: res.data.kept.join(", ") }), type: "warning" });
        router.refresh();
      } else toast.add({ title: Object.values(res?.errors ?? {})[0]?.[0] ?? res?.message ?? t("b.error"), type: "danger" });
    });
  return (
    <section className="rounded-lg border border-border bg-surface p-3">
      <div className="mb-2 flex flex-wrap items-center gap-2">
        <h3 className="text-[13px] font-semibold">{t("acc.title")}</h3>
        <span className="text-foreground-muted">{t("acc.hint")}</span>
        {all.length ? (
          <span className="text-foreground-muted tabular-nums">
            · {money(sum(all, "usd"))} / {t("acc.issued")} {money(sum(all, "issued"))} / {t("acc.balance")} {money(sum(all, "balance"))}
          </span>
        ) : null}
        <span className="ml-auto flex gap-2">
          {/* Edited by hand (2026-12-08): postbudget.accessories — the Merchandising Head for now. */}
          {canEdit ? (
            <Button type="button" size="sm" variant="outline" onClick={onEdit} disabled={dirty} title={dirty ? t("b.unsaved") : undefined}>
              <Pencil /> {t("acc.edit")}
            </Button>
          ) : null}
          {canImport && groups.some((g) => g.clearable) ? (
            <Button type="button" size="sm" variant="outline" className="text-danger" onClick={() => setAsk({ job: null })} disabled={dirty || pending} title={dirty ? t("b.unsaved") : undefined}>
              <Trash2 /> {t("acc.delete_all")}
            </Button>
          ) : null}
          {canImport ? (
            <Button type="button" size="sm" onClick={onImport} disabled={dirty} title={dirty ? t("b.unsaved") : undefined}>
              <FileUp /> {t("import.button")}
            </Button>
          ) : null}
        </span>
      </div>
      {groups.length === 0 ? (
        <p className="py-3 text-center text-foreground-muted">{t("acc.empty")}</p>
      ) : (
        <div className="max-h-[32rem] overflow-auto rounded border border-border">
          <table className="w-full border-collapse text-[11.5px]">
            <thead>
              <tr className="sticky top-0 z-[1] bg-[#eef2f7]">
                <th className={`${th} text-left`}>{t("acc.item")}</th>
                <th className={`${th} text-left`}>{t("acc.detail")}</th>
                <th className={`${th} text-left`}>{t("acc.supplier")}</th>
                <th className={`${th} text-left`}>{t("acc.unit")}</th>
                <th className={`${th} text-right`}>{t("acc.rate")}</th>
                <th className={`${th} text-right`}>{t("acc.cost_dz")}</th>
                <th className={`${th} text-right`}>{t("acc.usd")}</th>
                <th className={`${th} text-right`}>{t("acc.issued")}</th>
                <th className={`${th} text-right`}>{t("acc.balance")}</th>
                {canImport ? <th className={`${th} w-8`} /> : null}
              </tr>
            </thead>
            <tbody>
              {groups.map((g) => {
                const open = !shut.has(g.job_no);
                return (
                  <Fragment key={g.job_no}>
                    <tr className="cursor-pointer bg-[#f1f5f9] font-semibold" onClick={() => setShut((s) => { const x = new Set(s); x.has(g.job_no) ? x.delete(g.job_no) : x.add(g.job_no); return x; })}>
                      <td className={td} colSpan={6}>
                        {open ? "▾" : "▸"} {g.job_no}
                        {g.styles?.length ? <span className="font-normal"> · {g.styles.join(", ")}</span> : null}
                        <span className="font-normal text-foreground-muted"> ({g.lines.length})</span>
                        {g.sheets?.length ? <span className="ml-2 text-[10.5px] font-normal text-foreground-subtle">{t("acc.from_sheet", { list: g.sheets.join(", ") })}</span> : null}
                      </td>
                      <td className={`${td} text-right tabular-nums`}>{money(sum(g.lines, "usd"))}</td>
                      <td className={`${td} text-right tabular-nums`}>{money(sum(g.lines, "issued"))}</td>
                      <td className={`${td} text-right tabular-nums`}>{money(sum(g.lines, "balance"))}</td>
                      {canImport ? (
                        <td className={`${td} w-8 text-center`} onClick={(e) => e.stopPropagation()}>
                          <button
                            type="button"
                            disabled={!g.clearable || dirty || pending}
                            onClick={() => setAsk({ job: g.job_no })}
                            title={g.clearable ? t("acc.delete_job", { job: g.job_no }) : t("acc.issued_here")}
                            aria-label={t("acc.delete_job", { job: g.job_no })}
                            className="text-danger disabled:cursor-not-allowed disabled:text-foreground-subtle"
                          >
                            <Trash2 className="size-4" />
                          </button>
                        </td>
                      ) : null}
                    </tr>
                    {open
                      ? g.lines.map((l) => (
                          <tr key={l.id} className="odd:bg-white even:bg-[#f8fafc]">
                            <td className={td}>
                              {l.item}
                              {!l.known ? <span className="ml-1 rounded bg-[#fef3c7] px-1 text-[10px] text-[#92400e]">{t("acc.new_item")}</span> : null}
                            </td>
                            <td className={`${td} text-foreground-muted`}>{l.detail}</td>
                            <td className={td}>{l.supplier}</td>
                            <td className={td}>{l.unit}</td>
                            <td className={`${td} text-right tabular-nums`}>{l.rate !== null && l.rate !== undefined ? n(l.rate, 4) : ""}</td>
                            <td className={`${td} text-right tabular-nums`}>{l.cost_dz !== null && l.cost_dz !== undefined ? n(l.cost_dz, 4) : ""}</td>
                            <td className={`${td} text-right tabular-nums`}>{money(l.usd)}</td>
                            <td className={`${td} text-right tabular-nums`}>{l.issued ? money(l.issued) : "—"}</td>
                            <td className={cn(td, "text-right font-semibold tabular-nums", l.balance < 0 && "text-danger")}>{money(l.balance)}</td>
                            {canImport ? <td className={td} /> : null}
                          </tr>
                        ))
                      : null}
                  </Fragment>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
      <ConfirmDialog
        open={ask !== null}
        onOpenChange={(o) => !o && setAsk(null)}
        title={ask?.job ? t("acc.confirm_job", { job: ask.job }) : t("acc.confirm_all", { no: budget.budget_no })}
        description={t("acc.confirm_text")}
        confirmLabel={t("acc.delete")}
        loading={pending}
        onConfirm={clear}
      />
    </section>
  );
}

function Figure({ label, value, sub, warn, ok }) {
  return (
    <div className={cn("rounded border border-border bg-surface-muted/40 px-3 py-2", warn && "border-danger/40 bg-danger/5", ok && "border-[#16a34a]/40 bg-[#f0fdf4]")}>
      <div className="text-[11px] text-foreground-muted">{label}</div>
      <div className={cn("text-[15px] font-semibold tabular-nums", warn && "text-danger")}>{value}</div>
      {sub ? <div className="text-[11px] text-foreground-muted tabular-nums">{sub}</div> : null}
    </div>
  );
}

/** Step 6: the revisions kept (each as it was, then the budget now) — every head's total side by side, and job by job. */
function RevisionsModal({ open, onOpenChange, budgetNo, act, t }) {
  const [data, setData] = useState(null);
  useEffect(() => {
    if (!open) return;
    let alive = true;
    act("budgetRevisions", budgetNo).then((res) => alive && setData(res?.status === "success" ? res.data : { revisions: [], current: null }));
    return () => {
      alive = false;
    };
  }, [open, budgetNo, act]);
  const heads = ["YARN", "WOVEN", "KNIT", "DYE", "AOP", "EMB", "ACC", "CM"];
  const cols = data ? [...data.revisions.map((r) => ({ label: r.label, sub: `${r.pre_budget_no ?? ""} · ${t("rv.by", { by: r.revised_by ?? "—", at: dateTime12(r.revised_at, { short: true }) })}`, totals: r.totals, jobs: r.jobs })), data.current && { label: `${data.current.label} (${t("rv.current")})`, sub: data.current.pre_budget_no ?? "", totals: data.current.totals, jobs: data.current.jobs }].filter(Boolean) : [];
  const jobNos = [...new Set(cols.flatMap((c) => c.jobs.map((j) => j.job_no)))];
  return (
    <Modal open={open} onOpenChange={onOpenChange} title={t("rv.history_title", { no: budgetNo })} className="max-w-5xl">
      {data === null ? (
        <Loader2 className="mx-auto size-5 animate-spin text-foreground-muted" />
      ) : data.revisions.length === 0 ? (
        <p className="text-foreground-muted">{t("rv.none")}</p>
      ) : (
        <div className="max-h-[65vh] overflow-auto text-[11.5px]">
          <table className="w-full border-collapse">
            <thead>
              <tr className="bg-[#eef2f7]">
                <th className={`${th} text-left`}>{t("issue.f.item")}</th>
                {cols.map((c) => (
                  <th key={c.label} className={`${th} text-right`}>
                    {c.label}
                    <span className="block text-[10px] font-normal text-foreground-muted">{c.sub}</span>
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {[["fob_value", t("f.fob_value")], ...heads.map((h) => [h, t(`heads.${h}`)]), ["total_cost", t("f.total_cost")]].map(([k, label]) => (
                <tr key={k} className={k === "total_cost" ? "bg-[#eef2f7] font-semibold" : "odd:bg-white even:bg-[#f8fafc]"}>
                  <td className={`${td} font-semibold`}>{label}</td>
                  {cols.map((c) => (
                    <td key={c.label} className={`${td} text-right tabular-nums`}>
                      {money(c.totals?.[k] ?? 0)}
                    </td>
                  ))}
                </tr>
              ))}
              {jobNos.map((no) => (
                <tr key={no} className="text-foreground-muted">
                  <td className={td}>
                    {t("rv.job")} {no}
                  </td>
                  {cols.map((c) => {
                    const j = c.jobs.find((x) => x.job_no === no);
                    return (
                      <td key={c.label} className={`${td} text-right tabular-nums`} title={j?.styles?.join(", ")}>
                        {j ? money(Object.values(j.heads).reduce((a, v) => a + Number(v || 0), 0)) : "—"}
                      </td>
                    );
                  })}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Modal>
  );
}

/** The budget's audit log. */
function HistoryModal({ open, onOpenChange, budgetNo, act, t }) {
  const [rows, setRows] = useState(null);
  useEffect(() => {
    if (!open) return;
    let alive = true;
    act("history", budgetNo).then((res) => alive && setRows(res?.status === "success" ? res.data : []));
    return () => {
      alive = false;
    };
  }, [open, budgetNo, act]);
  return (
    <Modal open={open} onOpenChange={onOpenChange} title={t("b.history_title", { no: budgetNo })} className="max-w-3xl">
      {rows === null ? (
        <Loader2 className="mx-auto size-5 animate-spin text-foreground-muted" />
      ) : rows.length === 0 ? (
        <p className="text-foreground-muted">{t("b.history_empty")}</p>
      ) : (
        <div className="max-h-[60vh] overflow-auto text-[11.5px]">
          <table className="w-full border-collapse">
            <thead>
              <tr className="bg-[#eef2f7]">
                <th className={`${th} text-left`}>{t("b.when")}</th>
                <th className={`${th} text-left`}>{t("b.field")}</th>
                <th className={`${th} text-right`}>{t("b.old")}</th>
                <th className={`${th} text-right`}>{t("b.new_value")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r, i) => (
                <tr key={i} className="odd:bg-white even:bg-[#f8fafc]">
                  <td className={`${td} whitespace-nowrap`}>
                    <div>{dateTime12(r.at, { short: true })}</div>
                    <div className="text-foreground-muted">
                      {r.by ?? "—"} · {t(`b.kinds.${r.kind}`)}
                    </div>
                  </td>
                  <td className={td}>{headLabel(r.field, t)}</td>
                  <td className={`${td} text-right tabular-nums`}>{r.old ?? "—"}</td>
                  <td className={`${td} text-right tabular-nums`}>{r.new ?? "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Modal>
  );
}

const HEAD_CODES = ["YARN", "WOVEN", "KNIT", "DYE", "AOP", "EMB", "CM", "ACC"];
const FIELD_CODES = ["contract_no", "buyer_name", "budget_date", "remarks", "budget_no", "style", "qty", "fob_value"];

/** "26NCL00298 YARN" → "26NCL00298 Yarn"; a header field by its label. */
function headLabel(field, t) {
  if (!field) return "—";
  return field
    .split(" ")
    .map((w) => (HEAD_CODES.includes(w) ? t(`heads.${w}`) : FIELD_CODES.includes(w) ? t(`f.${w === "buyer_name" ? "buyer" : w}`) : w))
    .join(" ");
}

export { BudgetForm };
