import { forbidden } from "next/navigation";
import { apiFetch } from "@/lib/api-server";
import { BudgetList } from "@/components/postbudget/budget-list";
import { BudgetForm } from "@/components/postbudget/budget-form";
import { IssueScreen } from "@/components/postbudget/issue-screen";
import { IssueLog } from "@/components/postbudget/issue-log";
import { StatementSheet } from "@/components/postbudget/statement-sheet";
import { ColumnSetup } from "@/components/ordersummary/column-setup";
import { PendingReport, PsbDashboard } from "@/components/postbudget/reports";
import { CompareReport } from "@/components/postbudget/compare";
import { ReviseScreen } from "@/components/postbudget/revise";
import { AwaitingList } from "@/components/postbudget/awaiting";
import { psbAction } from "./actions";

/*
 * Post-Budget's screens (AnnotechERP 41), built step by step (plan
 * 2026-12-06). Step 1: the Budget List and the budget itself — new, or one
 * opened by its number (?budget=PSB-CNA-1226-0001, never an id).
 */

/** The address's query as a query string, arrays kept. */
function qs(query, only) {
  const p = new URLSearchParams();
  for (const [k, v] of Object.entries(query)) {
    if (!only.some((o) => k === o || k.startsWith(`${o}[`))) continue;
    for (const one of [v].flat()) if (one !== undefined && one !== null) p.append(k, String(one));
  }
  return p.toString();
}

/** ?budget=PSB-CNA-1226-0001 (a budget's number, a revision -R1). */
const budgetNo = (query) => (typeof query.budget === "string" && /^PSB-[A-Z0-9-]+$/.test(query.budget) ? query.budget : null);

const SCREENS = {
  "budget-list": async function render({ can }) {
    if (!can("postbudget.view") && !can("postbudget.create")) forbidden();
    return <BudgetList rows={await apiFetch("/post-budget/budgets")} canCreate={can("postbudget.create")} act={psbAction} />;
  },
  budget: async function render({ can, query }) {
    const no = budgetNo(query);
    if (!no && !can("postbudget.create")) forbidden();
    // A new budget comes from an approved Pre-Budget (user, 2026-12-07); the list marks the ones already used.
    const [meta, budget, pre] = await Promise.all([
      apiFetch("/post-budget/meta"),
      no ? apiFetch(`/post-budget/budgets/${encodeURIComponent(no)}`).catch(() => null) : null,
      !no ? apiFetch("/post-budget/pre-budgets").catch(() => ({ pre_budgets: [] })) : { pre_budgets: [] },
    ]);
    return <BudgetForm key={budget ? `${budget.budget_no}|${budget.version}` : "new"} meta={meta} budget={budget} missing={Boolean(no && !budget)} preBudgets={pre.pre_budgets} today={new Date(Date.now() + 6 * 3600 * 1000).toISOString().slice(0, 10)} canCreate={can("postbudget.create")} act={psbAction} startPre={!no && typeof query.pre === "string" && /^PB-[A-Z0-9-]+$/.test(query.pre) ? query.pre : null} />;
  },
  // Step 7: approved pre-budgets still without a post-budget.
  awaiting: async function render({ can }) {
    if (!can("postbudget.view") && !can("postbudget.create")) forbidden();
    return <AwaitingList rows={(await apiFetch("/post-budget/pre-budgets/awaiting")).rows} canCreate={can("postbudget.create")} />;
  },
  // ?contract=NCL/C&A/024/MAY/26 opens a contract for issue (its number, readable).
  issue: async function render({ can, query }) {
    if (!can("postbudget.issue")) forbidden();
    const contract = typeof query.contract === "string" && query.contract.length <= 120 ? query.contract : null;
    const [list, suppliers, data] = await Promise.all([
      apiFetch("/post-budget/issue/contracts"),
      apiFetch("/post-budget/issue/suppliers").catch(() => []),
      contract ? apiFetch(`/post-budget/issue/contract?contract=${encodeURIComponent(contract)}`).catch(() => null) : null,
    ]);
    const today = new Date(Date.now() + 6 * 3600 * 1000).toISOString().slice(0, 10);
    return <IssueScreen contracts={list.contracts} suppliers={suppliers} initial={data} today={today} act={psbAction} />;
  },
  "issue-log": async function render({ can }) {
    if (!can("postbudget.issue") && !can("postbudget.view")) forbidden();
    return <IssueLog initial={await apiFetch("/post-budget/issues")} act={psbAction} />;
  },
  // The Statement: its filters and page in the address (f[key][]=…), so a filtered view can be bookmarked.
  statement: async function render({ can, query }) {
    if (!can("postbudget.view") && !can("postbudget.issue")) forbidden();
    const q = qs(query, ["f", "r", "q", "page", "per_page"]);
    const [meta, data] = await Promise.all([apiFetch("/post-budget/statement/meta"), apiFetch(`/post-budget/statement?${q}`)]);
    return <StatementSheet meta={meta} data={data} queryString={q} act={psbAction} />;
  },
  dashboard: async function render({ can }) {
    if (!can("postbudget.view") && !can("postbudget.issue")) forbidden();
    return <PsbDashboard data={await apiFetch("/post-budget/dashboard")} />;
  },
  // The Contract Ledger: the Issue page's contract view, read only (?contract=…, its number).
  ledger: async function render({ can, query }) {
    if (!can("postbudget.view") && !can("postbudget.issue")) forbidden();
    const contract = typeof query.contract === "string" && query.contract.length <= 120 ? query.contract : null;
    const [list, data] = await Promise.all([
      apiFetch("/post-budget/issue/contracts"),
      contract ? apiFetch(`/post-budget/issue/contract?contract=${encodeURIComponent(contract)}`).catch(() => null) : null,
    ]);
    return <IssueScreen contracts={list.contracts} initial={data} today="" act={psbAction} readOnly />;
  },
  pending: async function render({ can }) {
    if (!can("postbudget.view") && !can("postbudget.issue")) forbidden();
    return <PendingReport initial={await apiFetch("/post-budget/reports/pending")} act={psbAction} />;
  },
  // Step 6: the revise after the pre-budget's (?budget=PSB-…, its number); a budget with nothing to revise says so.
  revise: async function render({ can, query }) {
    if (!can("postbudget.update")) forbidden();
    const no = budgetNo(query);
    const data = no ? await apiFetch(`/post-budget/budgets/${encodeURIComponent(no)}/revise`).catch((e) => ({ error: e?.message ?? "—" })) : { error: "—" };
    return <ReviseScreen data={data} budgetNo={no} act={psbAction} />;
  },
  // Pre vs Post vs Issued (step 5): ?view=budget|contract|buyer|job&head=…&from=&to=&buyer=&q=&pre= in the address, so a view can be bookmarked.
  compare: async function render({ can, query }) {
    if (!can("postbudget.view") && !can("postbudget.issue")) forbidden();
    const q = qs(query, ["view", "head", "from", "to", "buyer", "q", "pre"]);
    return <CompareReport initial={await apiFetch(`/post-budget/reports/compare${q ? `?${q}` : ""}`)} query={query} act={psbAction} />;
  },
  columns: async function render({ can }) {
    if (!can("postbudget.columns.manage")) forbidden();
    return <ColumnSetup data={await apiFetch("/post-budget/columns")} act={psbAction} />;
  },
};

export { SCREENS };
