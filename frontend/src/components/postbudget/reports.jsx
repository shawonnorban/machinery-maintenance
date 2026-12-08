"use client";

import Link from "next/link";
import { useState, useTransition } from "react";
import { AlertTriangle, CheckCircle2, Filter, Loader2 } from "lucide-react";
import { cn } from "@/lib/utils";
import { Button } from "@/components/ui/button";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { money, pct, th, td } from "./format";

/*
 * Post-Budget → Pending Issue and Dashboard (AnnotechERP 41, step 4).
 * Pending Issue: every open budget line still to issue — or issued over its
 * budget — by head or any text, with its contract, job, item, supplier,
 * budget, issued and balance. Dashboard: the open budgets' value, cost and
 * MATCHED, issued against budget, the overruns, each head, and the contracts
 * most still to issue (each opens in the Contract Ledger).
 */

const HEADS = ["YARN", "WOVEN", "KNIT", "DYE", "AOP", "EMB", "ACC", "CM"];
const ledger = (no) => `/post-budget/ledger?contract=${encodeURIComponent(no)}`;

function PendingReport({ initial, act }) {
  const t = useT("postbudget");
  const toast = useToastManager();
  const [f, setF] = useState({ show: "pending", head: "", q: "" });
  const [data, setData] = useState(initial);
  const [pending, start] = useTransition();
  const run = (next) =>
    start(async () => {
      const qs = new URLSearchParams(Object.entries(next).filter(([, v]) => v !== "")).toString();
      const res = await act("pendingReport", qs);
      if (res?.status === "success") setData(res.data);
      else toast.add({ title: res?.message ?? t("issue.error"), type: "danger" });
    });
  const set = (k) => (e) => setF((x) => ({ ...x, [k]: e.target.value }));
  const sum = (k) => data.rows.reduce((a, r) => a + r[k], 0);
  const input = "h-8 rounded border border-border-strong bg-surface px-2 text-[12px]";

  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <section className="flex flex-wrap items-end gap-3 rounded-lg border border-border bg-surface p-3">
        <label className="flex flex-col gap-1">
          <span className="font-semibold">{t("rp.show")}</span>
          <select className={input} value={f.show} onChange={set("show")}>
            <option value="pending">{t("rp.shows.pending")}</option>
            <option value="over">{t("rp.shows.over")}</option>
            <option value="all">{t("rp.shows.all")}</option>
          </select>
        </label>
        <label className="flex flex-col gap-1">
          <span className="font-semibold">{t("issue.f.item")}</span>
          <select className={input} value={f.head} onChange={set("head")}>
            <option value="">{t("issue.all_heads")}</option>
            {HEADS.map((h) => (
              <option key={h} value={h}>
                {t(`heads.${h}`)}
              </option>
            ))}
          </select>
        </label>
        <label className="flex min-w-72 flex-1 flex-col gap-1">
          <span className="font-semibold">&nbsp;</span>
          <input className={input} value={f.q} onChange={set("q")} placeholder={t("rp.search")} aria-label={t("rp.search")} onKeyDown={(e) => e.key === "Enter" && run(f)} />
        </label>
        <Button type="button" size="sm" onClick={() => run(f)} disabled={pending}>
          {pending ? <Loader2 className="animate-spin" /> : <Filter />} {t("issue.apply")}
        </Button>
      </section>
      <section className="rounded-lg border border-border bg-surface p-3">
        <h3 className="mb-2 text-[13px] font-semibold">
          {t("screens.pending")} <span className="font-normal text-foreground-muted">({t("issue.rows", { n: data.count })})</span>
        </h3>
        <div className="max-h-[70vh] overflow-auto rounded border border-border">
          <table className="w-full border-collapse text-[11.5px]">
            <thead>
              <tr className="sticky top-0 z-[1] bg-[#1e3a5f] text-white">
                <th className={`${th} text-left`}>{t("f.contract_no")}</th>
                <th className={`${th} text-left`}>{t("f.buyer")}</th>
                <th className={`${th} text-left`}>{t("f.budget_no")}</th>
                <th className={`${th} text-left`}>{t("f.job_no")}</th>
                <th className={`${th} text-left`}>{t("issue.f.item")}</th>
                <th className={`${th} text-left`}>{t("issue.f.supplier")}</th>
                <th className={`${th} text-right`}>{t("issue.budget")}</th>
                <th className={`${th} text-right`}>{t("issue.issued")}</th>
                <th className={`${th} text-right`}>{t("issue.balance")}</th>
              </tr>
            </thead>
            <tbody>
              {data.rows.length === 0 ? (
                <tr>
                  <td colSpan={9} className="px-3 py-8 text-center text-foreground-muted">
                    {t("issue.empty")}
                  </td>
                </tr>
              ) : (
                data.rows.map((r) => (
                  <tr key={r.id} className="odd:bg-white even:bg-[#f8fafc]">
                    <td className={`${td} font-semibold`}>
                      <Link href={ledger(r.contract_no)} className="text-brand hover:underline">
                        {r.contract_no}
                      </Link>
                    </td>
                    <td className={td}>{r.buyer}</td>
                    <td className={`${td} text-foreground-muted`}>{r.budget_no}</td>
                    <td className={td} title={r.jobs?.length > 1 ? r.job_no : undefined}>
                      {r.jobs?.length > 1 ? t("issue.all_jobs", { n: r.jobs.length }) : r.job_no}
                    </td>
                    <td className={td}>{r.head === "ACC" ? r.item : t(`heads.${r.head}`)}</td>
                    <td className={td}>{r.supplier}</td>
                    <td className={`${td} text-right tabular-nums`}>{money(r.usd)}</td>
                    <td className={`${td} text-right tabular-nums`}>{r.issued ? money(r.issued) : "—"}</td>
                    <td className={cn(td, "text-right font-semibold tabular-nums", r.balance < 0 && "text-danger")}>{money(r.balance)}</td>
                  </tr>
                ))
              )}
            </tbody>
            {data.rows.length ? (
              <tfoot>
                <tr className="bg-[#eef2f7] font-semibold">
                  <td className={`${td} text-right`} colSpan={6}>
                    {t("issue.total")}
                  </td>
                  <td className={`${td} text-right tabular-nums`}>{money(sum("usd"))}</td>
                  <td className={`${td} text-right tabular-nums`}>{money(sum("issued"))}</td>
                  <td className={cn(td, "text-right tabular-nums", sum("balance") < 0 && "text-danger")}>{money(sum("balance"))}</td>
                </tr>
              </tfoot>
            ) : null}
          </table>
        </div>
      </section>
    </div>
  );
}

function Card({ label, value, sub, tone }) {
  return (
    <div className={cn("rounded-lg border bg-surface px-4 py-3", tone === "bad" ? "border-danger/40 bg-danger/5" : tone === "ok" ? "border-[#16a34a]/40 bg-[#f0fdf4]" : "border-border")}>
      <div className="text-[11.5px] text-foreground-muted">{label}</div>
      <div className={cn("text-[20px] font-semibold tabular-nums", tone === "bad" && "text-danger")}>{value}</div>
      {sub ? <div className="flex items-center gap-1 text-[11px] text-foreground-muted">{sub}</div> : null}
    </div>
  );
}

function PsbDashboard({ data }) {
  const t = useT("postbudget");
  const issuedPct = data.usd > 0 ? (data.issued / data.usd) * 100 : null;
  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <Card label={t("rp.d.budgets")} value={data.budgets} sub={t("rp.d.contracts", { n: data.contracts })} />
        <Card label={t("rp.d.value")} value={money(data.value)} sub={`${t("rp.d.cost")} ${money(data.cost)} · ${pct(data.cost_pct)}`} />
        <Card
          label={t("f.matched")}
          value={data.not_matched ? t("rp.d.not_matched", { n: data.not_matched }) : t("rp.d.all_matched")}
          sub={
            data.not_matched ? (
              <>
                <AlertTriangle className="size-3" /> {t("rp.d.not_matched_hint")}
              </>
            ) : (
              <>
                <CheckCircle2 className="size-3" /> {t("f.matched_ok")}
              </>
            )
          }
          tone={data.not_matched ? "bad" : "ok"}
        />
        <Card label={t("rp.d.issued")} value={money(data.issued)} sub={`${t("issue.budget")} ${money(data.usd)} · ${pct(issuedPct)}`} />
        <Card label={t("rp.d.balance")} value={money(data.balance)} sub={t("rp.d.balance_hint")} />
        <Card label={t("rp.d.over")} value={data.over_lines} sub={money(data.over_usd)} tone={data.over_lines ? "bad" : undefined} />
        {/* Step 7: approved pre-budgets still without a post-budget. */}
        <Link href="/post-budget/awaiting" className="block rounded-lg transition-shadow hover:shadow-md">
          <Card label={t("aw.card")} value={data.awaiting ?? 0} sub={t("aw.card_sub")} tone={data.awaiting ? "bad" : "ok"} />
        </Link>
        {/* Pre vs Post (step 5): the open budgets made from a pre-budget — Post against Pre, and what is issued. */}
        <Link href="/post-budget/compare" className="block rounded-lg transition-shadow hover:shadow-md">
          <Card
            label={t("cmp.card")}
            value={data.compare?.budgets ? `${money(data.compare.post)}${data.compare.diff_pct !== null ? ` (${data.compare.diff_pct > 0 ? "+" : ""}${pct(data.compare.diff_pct)})` : ""}` : "—"}
            sub={data.compare?.budgets ? t("cmp.card_sub", { n: data.compare.budgets, pre: money(data.compare.pre), issued: money(data.compare.issued) }) : t("cmp.card_none")}
          />
        </Link>
      </div>
      <div className="grid gap-3 lg:grid-cols-2">
        <section className="rounded-lg border border-border bg-surface p-3">
          <h3 className="mb-2 text-[13px] font-semibold">{t("issue.heads")}</h3>
          <table className="w-full border-collapse text-[11.5px]">
            <thead>
              <tr className="bg-[#eef2f7]">
                <th className={`${th} text-left`}>{t("issue.f.item")}</th>
                <th className={`${th} text-right`}>{t("issue.budget")}</th>
                <th className={`${th} text-right`}>{t("issue.issued")}</th>
                <th className={`${th} text-right`}>{t("issue.balance")}</th>
              </tr>
            </thead>
            <tbody>
              {data.heads
                .filter((h) => h.usd || h.issued)
                .map((h) => (
                  <tr key={h.head} className="odd:bg-white even:bg-[#f8fafc]">
                    <td className={`${td} font-semibold`}>{t(`heads.${h.head}`)}</td>
                    <td className={`${td} text-right tabular-nums`}>{money(h.usd)}</td>
                    <td className={`${td} text-right tabular-nums`}>{money(h.issued)}</td>
                    <td className={cn(td, "text-right font-semibold tabular-nums", h.balance < 0 && "text-danger")}>{money(h.balance)}</td>
                  </tr>
                ))}
            </tbody>
          </table>
        </section>
        <section className="rounded-lg border border-border bg-surface p-3">
          <h3 className="mb-2 text-[13px] font-semibold">{t("rp.d.top")}</h3>
          <table className="w-full border-collapse text-[11.5px]">
            <thead>
              <tr className="bg-[#eef2f7]">
                <th className={`${th} text-left`}>{t("f.contract_no")}</th>
                <th className={`${th} text-left`}>{t("f.buyer")}</th>
                <th className={`${th} text-right`}>{t("issue.budget")}</th>
                <th className={`${th} text-right`}>{t("issue.issued")}</th>
                <th className={`${th} text-right`}>{t("issue.balance")}</th>
              </tr>
            </thead>
            <tbody>
              {data.top.map((c) => (
                <tr key={c.contract_no} className="odd:bg-white even:bg-[#f8fafc]">
                  <td className={`${td} font-semibold`}>
                    <Link href={ledger(c.contract_no)} className="text-brand hover:underline">
                      {c.contract_no}
                    </Link>
                    {c.over ? <span className="ml-1 rounded bg-danger/10 px-1 text-[10px] text-danger">{t("rp.d.over_n", { n: c.over })}</span> : null}
                  </td>
                  <td className={td}>{c.buyer}</td>
                  <td className={`${td} text-right tabular-nums`}>{money(c.usd)}</td>
                  <td className={`${td} text-right tabular-nums`}>{money(c.issued)}</td>
                  <td className={cn(td, "text-right font-semibold tabular-nums", c.balance < 0 && "text-danger")}>{money(c.balance)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      </div>
    </div>
  );
}

export { PendingReport, PsbDashboard };
