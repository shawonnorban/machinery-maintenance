"use client";

import { useState, useTransition } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Plus, Search, Trash2 } from "lucide-react";
import { buttonVariants } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { dateTime12 } from "@/lib/clock";
import { money, n, th, td } from "./format";

/*
 * Post-Budget → Budget List (AnnotechERP 41): every post-budget the user
 * reaches — contract, buyer, jobs, quantity, value and cost — newest change
 * first. A row opens the budget by its number. Delete (user, 2026-12-07):
 * an open budget with no live issue, for postbudget.delete — it frees its
 * jobs and its Pre-Budget for a new post-budget.
 */
function BudgetList({ rows, canCreate, act }) {
  const t = useT("postbudget");
  const router = useRouter();
  const toast = useToastManager();
  const [pending, start] = useTransition();
  const [askDelete, setAskDelete] = useState(null);
  const anyDelete = rows.some((r) => r.deletable || r.has_issues);
  const destroy = () =>
    start(async () => {
      const no = askDelete;
      const res = await act("deleteBudget", no);
      setAskDelete(null);
      if (res?.status === "success") {
        toast.add({ title: t("b.deleted", { no }), type: "success" });
        router.refresh();
      } else toast.add({ title: Object.values(res?.errors ?? {})[0]?.[0] ?? res?.message ?? t("b.error"), type: "danger" });
    });
  const [find, setFind] = useState("");
  const [onlyBad, setOnlyBad] = useState(false);
  const needle = find.trim().toLowerCase();
  const shown = rows
    .filter((r) => !needle || [r.budget_no, r.contract_no, r.buyer, ...(r.job_nos ?? [])].some((v) => String(v ?? "").toLowerCase().includes(needle)))
    .filter((r) => !onlyBad || !r.matched);
  const total = (k) => shown.reduce((a, r) => a + Number(r[k] ?? 0), 0);
  const open = (no) => `/post-budget/budget?budget=${encodeURIComponent(no)}`;

  return (
    <section className="rounded-lg border border-border bg-surface p-3 text-[12px]">
      <div className="mb-3 flex flex-wrap items-center gap-3">
        <h2 className="text-[15px] font-semibold">
          {t("screens.budget-list")} <span className="font-normal text-foreground-muted">({shown.length})</span>
        </h2>
        <label className="ml-auto flex items-center gap-1.5 text-[#b91c1c]">
          <input type="checkbox" checked={onlyBad} onChange={(e) => setOnlyBad(e.target.checked)} />
          {t("f.not_matched")} ({rows.filter((r) => !r.matched).length})
        </label>
        <span className="relative">
          <Search className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-foreground-subtle" />
          <input value={find} onChange={(e) => setFind(e.target.value)} placeholder={t("b.search")} aria-label={t("b.search")} className="h-8 w-72 rounded border border-border-strong bg-surface pr-2 pl-8 text-[12px]" />
        </span>
        {canCreate ? (
          <Link href="/post-budget/budget" className={buttonVariants({ size: "sm" })}>
            <Plus /> {t("b.new")}
          </Link>
        ) : null}
      </div>
      <div className="overflow-x-auto">
        <table className="w-full border-collapse text-[11.5px]">
          <thead>
            <tr className="bg-[#1e3a5f] text-white">
              <th className={`${th} text-center`}>SL</th>
              <th className={`${th} text-left`}>{t("f.budget_no")}</th>
              <th className={`${th} text-left`}>{t("f.contract_no")}</th>
              <th className={`${th} text-left`}>{t("f.buyer")}</th>
              <th className={`${th} text-left`}>{t("f.budget_date")}</th>
              <th className={`${th} text-left`}>{t("f.job_no")}</th>
              <th className={`${th} text-right`}>{t("f.qty")}</th>
              <th className={`${th} text-right`}>{t("f.fob_value")}</th>
              <th className={`${th} text-right`}>{t("heads.ACC")}</th>
              <th className={`${th} text-right`}>{t("heads.CM")}</th>
              <th className={`${th} text-right`}>{t("f.total_cost")}</th>
              <th className={`${th} text-right`}>{t("f.matched")}</th>
              <th className={`${th} text-left`}>{t("f.updated")}</th>
              {anyDelete ? <th className={`${th} text-center`}>{t("b.action")}</th> : null}
            </tr>
          </thead>
          <tbody>
            {shown.length === 0 ? (
              <tr>
                <td colSpan={anyDelete ? 14 : 13} className="px-3 py-8 text-center text-foreground-muted">
                  {rows.length ? t("b.none_found") : t("b.empty")}
                </td>
              </tr>
            ) : (
              shown.map((r, i) => (
                <tr key={r.budget_no} className="odd:bg-white even:bg-[#f8fafc] hover:bg-brand-subtle">
                  <td className={`${td} text-center tabular-nums`}>{i + 1}</td>
                  <td className={`${td} font-semibold whitespace-nowrap`}>
                    <Link href={open(r.budget_no)} className="text-brand hover:underline">
                      {r.budget_no}
                    </Link>
                    {r.status === "CLOSED" ? <span className="ml-1 rounded bg-[#e5e7eb] px-1 text-[10px] font-semibold text-[#374151]">{t("status.CLOSED")}</span> : null}
                    {r.pre_revision ? (
                      <span className={`ml-1 rounded px-1 text-[10px] font-semibold ${r.pre_revision.state === "ready" ? "bg-[#fef3c7] text-[#92400e]" : "bg-[#fefce8] text-[#854d0e]"}`} title={r.pre_revision.pre_no}>
                        {r.pre_revision.state === "ready" ? t("rv.revise_needed") : t("rv.held")}
                      </span>
                    ) : null}
                  </td>
                  <td className={`${td} font-semibold`}>{r.contract_no}</td>
                  <td className={td}>{r.buyer}</td>
                  <td className={`${td} whitespace-nowrap`}>{r.budget_date}</td>
                  <td className={`${td} max-w-72`} title={(r.job_nos ?? []).join(", ")}>
                    <span className="line-clamp-2">{(r.job_nos ?? []).join(", ")}</span>
                  </td>
                  <td className={`${td} text-right tabular-nums`}>{n(r.qty)}</td>
                  <td className={`${td} text-right tabular-nums`}>{money(r.fob_value, 2)}</td>
                  <td className={`${td} text-right tabular-nums`}>{money(r.acc, 2)}</td>
                  <td className={`${td} text-right tabular-nums`}>{money(r.cm, 2)}</td>
                  <td className={`${td} text-right font-semibold tabular-nums`}>{money(r.total_cost, 2)}</td>
                  <td className={`${td} text-right font-semibold tabular-nums ${r.matched ? "text-[#166534]" : "bg-[#fee2e2] text-[#b91c1c]"}`} title={r.matched ? undefined : t("f.matched_bad", { gap: money(r.gap, 2) })}>
                    {Number(r.matched_pct ?? 0).toFixed(2)}%
                  </td>
                  <td className={`${td} whitespace-nowrap text-foreground-muted`}>{dateTime12(r.updated_at, { short: true })}</td>
                  {anyDelete ? (
                    <td className={`${td} text-center`}>
                      {r.deletable || r.has_issues ? (
                        <button
                          type="button"
                          disabled={!r.deletable || pending}
                          onClick={() => setAskDelete(r.budget_no)}
                          title={r.deletable ? `${t("b.delete")} ${r.budget_no}` : t("v.has_issues")}
                          aria-label={`${t("b.delete")} ${r.budget_no}`}
                          className="inline-flex size-7 items-center justify-center rounded text-[#dc2626] hover:bg-[#fee2e2] disabled:cursor-not-allowed disabled:text-foreground-subtle disabled:hover:bg-transparent"
                        >
                          <Trash2 className="size-4" />
                        </button>
                      ) : null}
                    </td>
                  ) : null}
                </tr>
              ))
            )}
          </tbody>
          {shown.length ? (
            <tfoot>
              <tr className="bg-[#eef2f7] font-semibold">
                <td className={`${td} text-right`} colSpan={6}>
                  {t("b.total")}
                </td>
                <td className={`${td} text-right tabular-nums`}>{n(total("qty"))}</td>
                <td className={`${td} text-right tabular-nums`}>{money(total("fob_value"), 2)}</td>
                <td className={`${td} text-right tabular-nums`}>{money(total("acc"), 2)}</td>
                <td className={`${td} text-right tabular-nums`}>{money(total("cm"), 2)}</td>
                <td className={`${td} text-right tabular-nums`}>{money(total("total_cost"), 2)}</td>
                <td className={td} />
                <td className={td} />
                {anyDelete ? <td className={td} /> : null}
              </tr>
            </tfoot>
          ) : null}
        </table>
      </div>
      <ConfirmDialog open={Boolean(askDelete)} onOpenChange={(o) => !o && setAskDelete(null)} title={t("b.confirm_delete", { no: askDelete ?? "" })} description={t("b.confirm_delete_text")} confirmLabel={t("b.delete")} loading={pending} onConfirm={destroy} />
    </section>
  );
}

export { BudgetList };
