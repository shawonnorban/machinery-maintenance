"use server";

import { revalidatePath } from "next/cache";
import { apiFetch } from "@/lib/api-server";
import { ApiError } from "@/lib/api-error";

/*
 * Post-Budget (AnnotechERP 41): every call the screens make after the page
 * is drawn, through one `psbAction`.
 */

function fail(error) {
  if (error instanceof ApiError) return { status: "error", message: error.message, errors: error.errors };
  throw error;
}

const json = (method, body) => ({ method, body: body === undefined ? undefined : JSON.stringify(body) });
const enc = encodeURIComponent;

const CALLS = {
  preBudgetJobs: (no) => [`/post-budget/pre-budgets/${enc(no)}`, { method: "GET" }],
  createBudget: (body) => ["/post-budget/budgets", json("POST", body)],
  saveBudget: (no, body) => [`/post-budget/budgets/${enc(no)}`, json("PATCH", body)],
  deleteBudget: (no) => [`/post-budget/budgets/${enc(no)}`, json("DELETE")],
  // Step 6: the revise after the pre-budget's, and the revisions kept.
  reviseBudget: (no, body) => [`/post-budget/budgets/${enc(no)}/revise`, json("POST", body)],
  budgetRevisions: (no) => [`/post-budget/budgets/${enc(no)}/revisions`, { method: "GET" }],
  // Accessories edited by hand (2026-12-08).
  accessoryOptions: () => ["/post-budget/accessory-options", { method: "GET" }],
  saveAccessories: (no, body) => [`/post-budget/budgets/${enc(no)}/accessories`, json("PUT", body)],
  clearAccessories: (no, body) => [`/post-budget/budgets/${enc(no)}/accessories`, json("DELETE", body)],
  // Step 7: close when the contract is done, and reopen.
  closeBudget: (no, reason) => [`/post-budget/budgets/${enc(no)}/close`, json("POST", { reason })],
  reopenBudget: (no) => [`/post-budget/budgets/${enc(no)}/reopen`, json("POST", {})],
  // A budget's history; with no number, Column Setup's (its component calls "history" with nothing).
  history: (no) => [no ? `/post-budget/budgets/${enc(no)}/history` : "/post-budget/columns/history", { method: "GET" }],
  // Accessories Import (step 2): the workbook goes up through /api/post-budget/import (past a server action's 1 MB).
  importPreview: (no, body) => [`/post-budget/budgets/${enc(no)}/import/preview`, json("POST", body)],
  importCommit: (no, body) => [`/post-budget/budgets/${enc(no)}/import`, json("POST", body)],
  // Issue (step 3).
  issueContract: (contract) => [`/post-budget/issue/contract?contract=${enc(contract)}`, { method: "GET" }],
  issue: (body) => ["/post-budget/issues", json("POST", body)],
  cancelIssue: (no, reason) => [`/post-budget/issues/${enc(no)}/cancel`, json("POST", { reason })],
  issueLog: (qs) => [`/post-budget/issues${qs ? `?${qs}` : ""}`, { method: "GET" }],
  // Statement (step 4): the sheet's writes and header filters, and its Column Setup (the names Order Summary's sheet and Column Setup call).
  pendingReport: (qs) => [`/post-budget/reports/pending${qs ? `?${qs}` : ""}`, { method: "GET" }],
  // Pre vs Post vs Issued (step 5): the report by view, and one budget's heads, jobs and items.
  compareReport: (qs) => [`/post-budget/reports/compare${qs ? `?${qs}` : ""}`, { method: "GET" }],
  compareBudget: (no) => [`/post-budget/reports/compare/${enc(no)}`, { method: "GET" }],
  update: (rows) => ["/post-budget/statement", json("PATCH", { rows })],
  distinct: (qs, column) => [`/post-budget/statement/distinct?${qs ? `${qs}&` : ""}column=${encodeURIComponent(column)}`, { method: "GET" }],
  checkFormula: (body) => ["/post-budget/columns/check", json("POST", body)],
  saveColumn: (body, key) => [key ? `/post-budget/columns/${key}` : "/post-budget/columns", json(key ? "PATCH" : "POST", body)],
  freeze: (key) => ["/post-budget/columns/freeze", json("PUT", { key })],
  columnVisibility: (key, hidden) => [`/post-budget/columns/${key}/visibility`, json("PATCH", { hidden })],
  deleteColumn: (key) => [`/post-budget/columns/${key}`, json("DELETE")],
  saveGroup: (body, id) => [id ? `/post-budget/groups/${id}` : "/post-budget/groups", json(id ? "PATCH" : "POST", body)],
};

const READS = new Set(["preBudgetJobs", "history", "importPreview", "issueContract", "issueLog", "distinct", "checkFormula", "pendingReport", "compareReport", "compareBudget", "budgetRevisions", "accessoryOptions"]);

async function psbAction(name, ...args) {
  const call = CALLS[name];
  if (!call) return { status: "error", message: `Unknown action ${name}` };
  try {
    const [path, options] = call(...args);
    const data = await apiFetch(path, options);
    if (!READS.has(name)) revalidatePath("/post-budget", "layout");
    return { status: "success", data };
  } catch (error) {
    return fail(error);
  }
}

export { psbAction };
