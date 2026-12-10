"use client";

import { Repeat } from "lucide-react";
import { useT } from "@/lib/i18n";

/*
 * Re-Order (user, 2026-11-30): a budget started from an approved budget of
 * the same styles. `full`: "Re-Order of PB-…" linking to that budget (a
 * budget's own page); else a small "Re-Order" pill for a list row.
 */
function ReorderBadge({ of, full = false }) {
  const t = useT("prebudget");
  if (!of) return null;
  const cls = "inline-flex items-center gap-1 rounded-full border border-warning/50 bg-warning-subtle px-2 py-0.5 text-[11px] font-semibold text-warning whitespace-nowrap align-middle";
  if (!full) {
    return (
      <span className={cls} title={t("reorder.of", { no: of })}>
        <Repeat className="size-3" /> {t("reorder.badge")}
      </span>
    );
  }
  return (
    <a href={`/pre-budget/budget-finalized?budget=${encodeURIComponent(of)}`} className={`${cls} hover:border-warning`} title={t("reorder.of_hint", { no: of })}>
      <Repeat className="size-3" /> {t("reorder.of", { no: of })}
    </a>
  );
}

export { ReorderBadge };
