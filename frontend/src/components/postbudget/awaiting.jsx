"use client";

import Link from "next/link";
import { useState } from "react";
import { Plus, Search } from "lucide-react";
import { cn } from "@/lib/utils";
import { buttonVariants } from "@/components/ui/button";
import { useT } from "@/lib/i18n";
import { dateTime12 } from "@/lib/clock";
import { th, td } from "./format";

/*
 * Post-Budget → Post-Budget to Make (AnnotechERP 41 step 7, 2026-12-07):
 * approved Pre-Budgets that have no Post-Budget yet, waiting longest first —
 * how long since the approval (red past a week), its buyer, contract, styles
 * and jobs, and a button that opens a new Post-Budget with it picked.
 */
function AwaitingList({ rows, canCreate }) {
  const t = useT("postbudget");
  const [find, setFind] = useState("");
  const needle = find.trim().toLowerCase();
  const shown = rows.filter((r) => !needle || [r.budget_no, r.buyer, r.contract_no, ...(r.jobs ?? [])].some((v) => String(v ?? "").toLowerCase().includes(needle)));

  return (
    <section className="rounded-lg border border-border bg-surface p-3 text-[12px]">
      <div className="mb-3 flex flex-wrap items-center gap-3">
        <h2 className="text-[15px] font-semibold">
          {t("aw.title")} <span className="font-normal text-foreground-muted">({shown.length})</span>
        </h2>
        <span className="relative ml-auto">
          <Search className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-foreground-subtle" />
          <input value={find} onChange={(e) => setFind(e.target.value)} placeholder={t("aw.search")} aria-label={t("aw.search")} className="h-8 w-72 rounded border border-border-strong bg-surface pr-2 pl-8 text-[12px]" />
        </span>
      </div>
      <div className="overflow-x-auto">
        <table className="w-full border-collapse text-[11.5px]">
          <thead>
            <tr className="bg-[#1e3a5f] text-white">
              <th className={`${th} text-center`}>SL</th>
              <th className={`${th} text-left`}>{t("aw.pre")}</th>
              <th className={`${th} text-left`}>{t("aw.buyer")}</th>
              <th className={`${th} text-left`}>{t("aw.contract")}</th>
              <th className={`${th} text-right`}>{t("aw.styles")}</th>
              <th className={`${th} text-left`}>{t("aw.jobs")}</th>
              <th className={`${th} text-left`}>{t("aw.approved")}</th>
              <th className={`${th} text-right`}>{t("aw.days")}</th>
              {canCreate ? <th className={`${th} w-40`} /> : null}
            </tr>
          </thead>
          <tbody>
            {shown.length === 0 ? (
              <tr>
                <td colSpan={canCreate ? 9 : 8} className="px-3 py-8 text-center text-foreground-muted">
                  {t("aw.none")}
                </td>
              </tr>
            ) : (
              shown.map((r, i) => (
                <tr key={r.budget_no} className="odd:bg-white even:bg-[#f8fafc]">
                  <td className={`${td} text-center tabular-nums`}>{i + 1}</td>
                  <td className={`${td} font-semibold whitespace-nowrap`}>{r.budget_no}</td>
                  <td className={td}>{r.buyer}</td>
                  <td className={td}>{r.contract_no}</td>
                  <td className={`${td} text-right tabular-nums`}>{r.styles}</td>
                  <td className={`${td} max-w-72`} title={(r.jobs ?? []).join(", ")}>
                    <span className="line-clamp-2">{(r.jobs ?? []).join(", ") || "—"}</span>
                  </td>
                  <td className={`${td} whitespace-nowrap text-foreground-muted`}>{dateTime12(r.approved_at, { short: true })}</td>
                  <td className={cn(td, "text-right font-semibold tabular-nums", r.days > 7 && "bg-danger/10 text-danger")}>{r.days ? t("aw.days_n", { n: r.days }) : t("aw.today")}</td>
                  {canCreate ? (
                    <td className={`${td} text-center`}>
                      <Link href={`/post-budget/budget?pre=${encodeURIComponent(r.budget_no)}`} className={buttonVariants({ size: "sm" })}>
                        <Plus /> {t("aw.make")}
                      </Link>
                    </td>
                  ) : null}
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>
    </section>
  );
}

export { AwaitingList };
