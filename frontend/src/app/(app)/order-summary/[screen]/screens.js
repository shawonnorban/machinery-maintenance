import { forbidden, redirect } from "next/navigation";
import { apiFetch } from "@/lib/api-server";
import { OrderSheet } from "@/components/ordersummary/sheet";
import { OsDashboard } from "@/components/ordersummary/dashboard";
import { PendingSummary, BuyerMonthReport, AuditLog } from "@/components/ordersummary/reports";
import { ColumnSetup } from "@/components/ordersummary/column-setup";
import { TeamSetup } from "@/components/ordersummary/teams";
import { MailSchedule } from "@/components/ordersummary/mail";
import { ColumnAccess } from "@/components/ordersummary/column-access";
import { osAction } from "./actions";

// JOB No in the company's form (26NCL00001): the year and the row's Factory fill themselves, the user types the number.
const JOB_NO = { column: "job_no", factory: "factory", url: "/api/job-numbers?module=os" };

/*
 * Order Summary's ten screens (AnnotechERP 32). The sheet's filters, sort,
 * season tab and page live in the address (f[key][]=…, r[key][from]=…), so a
 * filtered view can be bookmarked or sent.
 */

/** The address's query as a query string, arrays kept (f[buyer][]=H&M&f[buyer][]=Next). */
function qs(query, only = null) {
  const p = new URLSearchParams();
  for (const [k, v] of Object.entries(query)) {
    if (only && !only.some((o) => k === o || k.startsWith(`${o}[`))) continue;
    for (const one of [v].flat()) if (one !== undefined && one !== null) p.append(k, String(one));
  }
  return p.toString();
}

const SHEET_KEYS = ["f", "r", "q", "season", "sort", "dir", "page", "per_page", "entry_from", "entry_to", "notice"]; // notice: a notification's own rows

const SCREENS = {
  list: async function render({ query }) {
    // Opened (or refreshed) with no filter: the orders of the latest Last Update Date only — the user clears
    // or changes it from the column's filter; with every filter cleared (`all=1`) the whole list shows.
    const filtered = Object.keys(query).some((k) => k.startsWith("f[") || k.startsWith("r[") || k === "q" || k === "season" || k === "all" || k === "notice");
    if (!filtered) {
      const dates = await apiFetch("/order-summary/orders/distinct?column=last_update").catch(() => []);
      const latest = (dates ?? []).map((d) => d.value).filter(Boolean).sort().at(-1);
      if (latest) {
        const p = new URLSearchParams(qs(query, SHEET_KEYS));
        p.append("f[last_update][]", latest);
        redirect(`/order-summary/list?${p}`);
      }
    }
    const q = qs(query, SHEET_KEYS);
    const [meta, data] = await Promise.all([apiFetch("/order-summary/meta"), apiFetch(`/order-summary/orders?${q}`)]);
    return <OrderSheet mode="list" meta={meta} data={data} queryString={q} act={osAction} config={{ defaultFilter: "last_update", jobNo: JOB_NO, reorder: true }} />;
  },
  new: async function render({ can }) {
    if (!can("ordersummary.create")) forbidden();
    const meta = await apiFetch("/order-summary/meta");
    return <OrderSheet mode="new" meta={meta} data={null} queryString="" act={osAction} config={{ jobNo: JOB_NO }} />;
  },
  dashboard: async function render() {
    return <OsDashboard data={await apiFetch("/order-summary/dashboard")} />;
  },
  // LDD and RFI Pending Summary are one page now (user, 2026-12-01): the old addresses open it on their basis.
  pending: async function render({ query }) {
    const keys = ["basis", "type", "buyer", "order_type", "season", "department", "item", "factory", "merchandiser", "urgency", "from", "to"];
    return <PendingSummary data={await apiFetch(`/order-summary/reports/pending-summary?${qs(query, keys)}`)} query={query} />;
  },
  ldd: async function render({ query }) {
    redirect(`/order-summary/pending?${new URLSearchParams({ ...(query.type ? { type: query.type } : {}), basis: "ldd" })}`);
  },
  rfi: async function render({ query }) {
    redirect(`/order-summary/pending?${new URLSearchParams({ ...(query.type ? { type: query.type } : {}), basis: "rfi" })}`);
  },
  "buyer-month": async function render({ query }) {
    const basis = query.basis === "rfi" ? "rfi" : "ldd";
    return <BuyerMonthReport basis={basis} data={await apiFetch(`/order-summary/reports/buyer-month/${basis}?${qs(query, ["view", "year", "buyer", "shipment_status", "order_type", "season"])}`)} query={query} />;
  },
  audit: async function render({ query }) {
    return <AuditLog data={await apiFetch(`/order-summary/audit-log?${qs(query, ["from", "to", "kind", "user", "q", "page"])}`)} query={query} />;
  },
  columns: async function render() {
    return <ColumnSetup data={await apiFetch("/order-summary/columns")} act={osAction} />;
  },
  teams: async function render() {
    return <TeamSetup data={await apiFetch("/order-summary/teams")} act={osAction} />;
  },
  access: async function render({ can }) {
    if (!can("ordersummary.columns.manage")) forbidden();
    return <ColumnAccess data={await apiFetch("/order-summary/column-profiles?sheet=os")} act={osAction} />;
  },
  mail: async function render({ can }) {
    if (!can("ordersummary.mail.manage")) forbidden();
    return <MailSchedule data={await apiFetch("/order-summary/mail-settings")} act={osAction} />;
  },
};

export { SCREENS };
