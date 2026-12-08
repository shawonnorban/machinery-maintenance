"use client";

import { useMemo } from "react";
import { OrderSheet } from "@/components/ordersummary/sheet";

/*
 * Post-Budget → Statement (AnnotechERP 41, step 4): Order Summary's sheet on
 * the budgets — Norban's Statement of Budget Sheet, every column as Column
 * Setup makes it, a filter on each header, the totals row, Bulk Edit of the
 * typed columns (Yarn KGS, the purchases, Remarks; the worked-out and formula
 * ones are read only), MATCHED and the balances red by their colour rules,
 * Excel out in the Statement's layout and the print. No row is added or
 * deleted here: a row is a budget.
 */

const DEFAULT_COLUMNS = [
  "serial_no", "budget_no", "contract_no", "buyer", "budget_date", "job_no", "qty", "value", "yarn", "knitting", "dyeing", "woven", "aop",
  "accessories", "embellishment", "cm", "total_cost", "yarn_pct", "fabric_pct", "accessories_pct", "embellishment_pct", "cm_pct", "total_cost_pct",
  "matched", "gap", "acc_issued", "acc_balance", "issued", "balance", "over_lines",
];

function StatementSheet({ meta, data, queryString, act }) {
  const config = useMemo(
    () => ({
      viewKey: "postbudget.statement",
      listPath: "/post-budget/statement",
      artworkUrl: null,
      titleKeys: ["budget_no", "contract_no"],
      defaultColumns: DEFAULT_COLUMNS,
      rowHeight: { new: 36, list: 36 },
      fillHeight: { list: true },
      companions: null,
      copy: false,
      jobNo: null,
      excelUrl: meta.can.export ? "/api/post-budget/statement-export" : null,
      printUrl: "/print/post-budget",
      toolbarExtra: null,
    }),
    [meta.can.export],
  );

  return <OrderSheet mode="list" meta={meta} data={data} queryString={queryString} act={act} config={config} />;
}

export { StatementSheet };
