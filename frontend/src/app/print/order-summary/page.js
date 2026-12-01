import { apiFetch } from "@/lib/api-server";
import { getT } from "@/lib/i18n-server";
import { PrintFrame } from "@/components/prebudget/print/print-frame";
import { OrderSummaryPrint, orderSummaryScale } from "@/components/ordersummary/print-sheet";

export const metadata = { title: "Order-Summary" };

// View All's filters (f / r / q / season), sort, the shown columns (cols) and the ticked rows (selected).
const listQuery = (q, perPage = "all") => {
  const out = new URLSearchParams();
  for (const [k, v] of Object.entries(q)) {
    if (/^(f|r)\[/.test(k) || ["q", "season", "sort", "dir"].includes(k)) (Array.isArray(v) ? v : [v]).forEach((x) => out.append(k, x));
  }
  out.set("per_page", perPage);
  return out.toString();
};

/** At most this many orders in one print (with no rows ticked): more would take minutes and may not open at all. */
const MAX_ROWS = 500;

/** Order Summary → Print (A4 Landscape, opens the print dialog): what View All shows, laid out like the book. */
const note = (text) => <p style={{ padding: 24, fontFamily: "Segoe UI, Nirmala UI, Arial, sans-serif", fontSize: 14 }}>{text}</p>;

/** What the print shows: the rows and columns, or a message (too many orders, or the error). Fetched apart from the page's JSX. */
async function load(q, t) {
  try {
    // Too many orders for one print (user, 2026-12-01): asked to narrow it first, before every row is fetched.
    if (!String(q.selected ?? "").trim()) {
      const head = await apiFetch(`/order-summary/orders?${listQuery(q, "25")}`);
      if ((head.page?.total ?? 0) > MAX_ROWS) return { message: t("sheet.print_too_many", { n: head.page.total, max: MAX_ROWS }) };
    }
    const [meta, data] = await Promise.all([apiFetch("/order-summary/meta"), apiFetch(`/order-summary/orders?${listQuery(q)}`)]);
    const want = String(q.cols ?? "").split(",").filter(Boolean);
    const byKey = new Map(meta.columns.filter((c) => c.access !== "none").map((c) => [c.key, c]));
    const columns = (want.length ? want : meta.columns.map((c) => c.key)).map((k) => byKey.get(k)).filter(Boolean);
    const picked = new Set(String(q.selected ?? "").split(",").filter(Boolean));
    return { columns, groups: meta.groups, totals: data.totals, rows: picked.size ? data.rows.filter((r) => picked.has(r.id)) : data.rows };
  } catch (e) {
    return { message: e?.message ?? "Error" };
  }
}

export default async function OrderSummaryPrintPage({ searchParams }) {
  const q = (await searchParams) ?? {};
  const t = await getT("ordersummary");
  const got = await load(q, t);
  if (got.message) return note(got.message);
  return (
    <PrintFrame title={t("sheet.print_title")} scale={orderSummaryScale(got.columns)}>
      <OrderSummaryPrint rows={got.rows} columns={got.columns} groups={got.groups} totals={got.totals} />
    </PrintFrame>
  );
}
