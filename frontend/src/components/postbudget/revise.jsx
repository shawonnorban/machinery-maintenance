"use client";

import Link from "next/link";
import { Fragment, useState, useTransition } from "react";
import { useRouter } from "next/navigation";
import { ArrowLeft, Loader2, Save } from "lucide-react";
import { cn } from "@/lib/utils";
import { Button, buttonVariants } from "@/components/ui/button";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { amount, money, n, th, td } from "./format";

/*
 * Post-Budget → Revise (AnnotechERP 41 step 6, user 2026-12-07): the
 * pre-budget was revised and its revision approved; the post-budget follows.
 * For each job and head: the post-budget now, the pre-budget before and
 * after, the change, and the post-budget after (now + change — hand changes
 * stay). "After" can be changed. Styles new in the pre-budget come as rows
 * (their Job No typed where the pre-budget gives none); a job whose styles the
 * pre-budget dropped goes when saved (kept when issued against, or if the
 * merchandiser keeps it). Accessories come from the import: only shown.
 * Saving keeps the old revision and numbers the budget with the new one.
 */

const asText = (v) => (v === null || v === undefined ? "" : String(Math.round(Number(v) * 100) / 100));

function ReviseScreen({ data, budgetNo, act }) {
  const t = useT("postbudget");
  const router = useRouter();
  const toast = useToastManager();
  const [pending, start] = useTransition();
  const manual = data?.manual ?? [];
  const [rows, setRows] = useState(() =>
    (data?.jobs ?? []).map((j, i) => ({
      ...j,
      key: `r${i}`,
      jobText: j.job_no ?? "",
      keep: j.gone && j.issued > 0, // issued against: kept, whatever
      qtyText: asText(j.qty.next),
      fobText: asText(j.fob_value.next),
      headText: Object.fromEntries(manual.map((h) => [h, j.heads[h].next === null ? "" : asText(j.heads[h].next)])),
    })),
  );

  if (!data || data.error) {
    return (
      <section className="rounded-lg border border-border bg-surface p-6 text-center text-[13px] text-foreground-muted">
        {data?.error ?? "—"} ·{" "}
        <Link href={budgetNo ? `/post-budget/budget?budget=${encodeURIComponent(budgetNo)}` : "/post-budget/budget-list"} className="text-brand hover:underline">
          {t("b.back")}
        </Link>
      </section>
    );
  }

  const set = (key, patch) => setRows((rs) => rs.map((r) => (r.key === key ? { ...r, ...patch } : r)));
  const kept = rows.filter((r) => !r.gone || r.keep);
  const bad = kept.some((r) => !r.jobText.trim() || Number.isNaN(amount(r.qtyText)) || Number.isNaN(amount(r.fobText)) || manual.some((h) => Number.isNaN(amount(r.headText[h])) || (amount(r.headText[h]) ?? 0) < 0));
  const total = (h) => kept.reduce((a, r) => a + (amount(r.headText[h]) || 0), 0);
  const totalNow = (h) => rows.reduce((a, r) => a + (r.heads[h].now || 0), 0);

  const save = () => {
    if (bad) return toast.add({ title: t("b.job_needed"), type: "danger" });
    start(async () => {
      const res = await act("reviseBudget", data.budget_no, {
        version: data.version,
        contract_no: data.contract_no,
        buyer_id: data.buyer_id,
        budget_date: data.budget_date,
        remarks: data.remarks,
        jobs: kept.map((r) => ({
          job_no: r.jobText.trim(),
          style: r.styles.join(", ") || null,
          styles: r.styles,
          pre_keys: r.pre_keys,
          qty: amount(r.qtyText) ?? 0,
          fob_value: amount(r.fobText) ?? 0,
          heads: Object.fromEntries(manual.map((h) => [h, amount(r.headText[h])])),
        })),
      });
      if (res?.status === "success") {
        toast.add({ title: t("rv.done", { no: res.data.budget_no }), type: "success" });
        router.push(`/post-budget/budget?budget=${encodeURIComponent(res.data.budget_no)}`);
      } else toast.add({ title: Object.values(res?.errors ?? {})[0]?.[0] ?? res?.message ?? t("b.error"), type: "danger" });
    });
  };

  const cell = "h-7 w-full min-w-24 rounded border border-border-strong bg-white px-1.5 text-right text-[11.5px] tabular-nums focus:border-brand focus:outline-none";

  return (
    <div className="flex flex-col gap-3 pb-6 text-[12px]">
      <section className="rounded-lg border border-brand/40 bg-surface p-3">
        <div className="flex flex-wrap items-center gap-2">
          <h2 className="text-[15px] font-semibold">{t("rv.title", { no: data.budget_no, next: data.next_label })}</h2>
          <span className="text-foreground-muted">
            {data.contract_no} · {data.buyer} · {data.pre_old} → <b>{data.pre_new}</b>
          </span>
          <Link href={`/post-budget/budget?budget=${encodeURIComponent(data.budget_no)}`} className={cn(buttonVariants({ size: "sm", variant: "outline" }), "ml-auto")}>
            <ArrowLeft /> {data.budget_no}
          </Link>
        </div>
        <p className="mt-1 text-foreground-muted">{t("rv.hint")}</p>
      </section>

      <section className="rounded-lg border border-border bg-surface p-3">
        <div className="overflow-x-auto">
          <table className="w-full border-collapse text-[11.5px]">
            <thead>
              <tr className="bg-[#1e3a5f] text-white">
                <th className={`${th} text-left`}>{t("f.job_no")}</th>
                <th className={`${th} text-left`}>{t("rv.styles")}</th>
                <th className={`${th} text-right`}>{t("f.qty")}</th>
                <th className={`${th} text-right`}>{t("f.fob_value")}</th>
                {manual.map((h) => (
                  <th key={h} className={`${th} text-right`}>
                    {t(`heads.${h}`)}
                  </th>
                ))}
                <th className={`${th} text-right`}>{t("heads.ACC")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => {
                const out = r.gone && !r.keep;
                return (
                  <tr key={r.key} className={cn(out ? "bg-[#fef2f2] text-foreground-subtle line-through" : r.new ? "bg-[#eef2ff]" : "odd:bg-white even:bg-[#f8fafc]")}>
                    <td className={`${td} align-top`}>
                      {r.job_locked || r.id ? <span className="font-semibold">{r.jobText}</span> : <input className={cn(cell, "text-left font-semibold", !r.jobText.trim() && "border-danger bg-danger/5")} value={r.jobText} placeholder={t("b.type_job")} onChange={(e) => set(r.key, { jobText: e.target.value })} aria-label={`${t("f.job_no")} ${r.styles.join(", ")}`} />}
                      {r.new ? <span className="mt-0.5 block text-[10.5px] font-semibold text-[#3730a3] no-underline">{t("rv.new_row")}</span> : null}
                      {r.gone ? (
                        <span className="mt-0.5 block text-[10.5px] font-semibold text-danger no-underline">
                          {r.issued > 0 ? (
                            t("rv.gone_issued")
                          ) : (
                            <>
                              {t("rv.gone")}{" "}
                              <label className="ml-1 inline-flex items-center gap-1 font-normal text-foreground">
                                <input type="checkbox" checked={r.keep} onChange={(e) => set(r.key, { keep: e.target.checked })} /> {t("rv.keep")}
                              </label>
                            </>
                          )}
                        </span>
                      ) : null}
                    </td>
                    <td className={`${td} align-top`}>{r.styles.join(", ")}</td>
                    <td className={`${td} align-top`}>
                      <input className={cell} value={r.qtyText} disabled={out} inputMode="decimal" onChange={(e) => set(r.key, { qtyText: e.target.value })} aria-label={`${t("f.qty")} ${r.jobText}`} />
                      <span className="block text-[10.5px] text-foreground-muted">
                        {n(r.qty.now)} {Math.abs(r.qty.change) >= 0.0005 ? <b>{`${r.qty.change > 0 ? "+" : "−"}${n(Math.abs(r.qty.change))}`}</b> : null}
                      </span>
                    </td>
                    <td className={`${td} align-top`}>
                      <input className={cell} value={r.fobText} disabled={out} inputMode="decimal" onChange={(e) => set(r.key, { fobText: e.target.value })} aria-label={`${t("f.fob_value")} ${r.jobText}`} />
                      <Sub x={{ now: r.fob_value.now, change: r.fob_value.change }} t={t} />
                    </td>
                    {manual.map((h) => (
                      <td key={h} className={`${td} align-top`}>
                        <input
                          className={cn(cell, Number.isNaN(amount(r.headText[h])) || (amount(r.headText[h]) ?? 0) < 0 ? "border-danger bg-danger/5" : Math.abs(r.heads[h].change) >= 0.005 && "border-[#f59e0b] bg-[#fffbeb]")}
                          value={r.headText[h]}
                          disabled={out}
                          inputMode="decimal"
                          onChange={(e) => set(r.key, { headText: { ...r.headText, [h]: e.target.value } })}
                          aria-label={`${t(`heads.${h}`)} ${r.jobText}`}
                        />
                        <Sub x={r.heads[h]} t={t} />
                      </td>
                    ))}
                    <td className={`${td} align-top text-right text-[10.5px] text-foreground-muted`} title={t("rv.acc", { old: money(r.acc.pre_old), new: money(r.acc.pre_new) })}>
                      {money(r.acc.pre_old)} → {money(r.acc.pre_new)}
                    </td>
                  </tr>
                );
              })}
            </tbody>
            <tfoot>
              <tr className="bg-[#eef2f7] font-semibold">
                <td className={`${td} text-right`} colSpan={4}>
                  {t("rv.total")}
                </td>
                {manual.map((h) => (
                  <Fragment key={h}>
                    <td className={`${td} text-right tabular-nums`}>
                      {money(total(h))}
                      <span className="block text-[10.5px] font-normal text-foreground-muted">{money(totalNow(h))}</span>
                    </td>
                  </Fragment>
                ))}
                <td className={td} />
              </tr>
            </tfoot>
          </table>
        </div>
        <div className="mt-3 flex items-center justify-end gap-3">
          <Button type="button" onClick={save} disabled={pending || bad}>
            {pending ? <Loader2 className="animate-spin" /> : <Save />} {pending ? t("rv.saving") : t("rv.save")}
          </Button>
        </div>
      </section>
    </div>
  );
}

/** Under an "after" box: the post-budget now and the pre-budget's change (its before → after on hover). */
function Sub({ x, t }) {
  const title = x.pre_old === undefined ? undefined : `${t("rv.pre_old")} ${money(x.pre_old)} → ${t("rv.pre_new")} ${money(x.pre_new)}`;
  return (
    <span className="block text-[10.5px] whitespace-nowrap text-foreground-muted" title={title}>
      {x.now === null ? "—" : money(x.now)} {Math.abs(x.change) >= 0.005 ? <b className={x.change > 0 ? "text-[#b45309]" : "text-[#047857]"}>{`${x.change > 0 ? "+" : "−"}${money(Math.abs(x.change))}`}</b> : null}
    </span>
  );
}

export { ReviseScreen };
