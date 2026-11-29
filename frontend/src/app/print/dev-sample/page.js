import { apiFetch } from "@/lib/api-server";
import { getT } from "@/lib/i18n-server";
import { PrintFrame } from "@/components/prebudget/print/print-frame";
import { OrderSummaryPrint, orderSummaryScale } from "@/components/ordersummary/print-sheet";

export const metadata = { title: "Dev-Samples" };

// View All's filters (f / r / q), the shown columns (cols) and the ticked rows (selected).
const listQuery = (q) => {
  const out = new URLSearchParams();
  for (const [k, v] of Object.entries(q)) {
    if (/^(f|r)\[/.test(k) || ["q", "sort", "dir"].includes(k)) (Array.isArray(v) ? v : [v]).forEach((x) => out.append(k, x));
  }
  out.set("per_page", "all");
  return out.toString();
};

/**
 * Dev Sample Status → Print (user, 2026-11-29; A4 Landscape, opens the print
 * dialog): what View All shows — laid out as Order Summary's print, the
 * same sheet engine. Only with devsample.print.
 */
export default async function DevSamplePrintPage({ searchParams }) {
  const q = (await searchParams) ?? {};
  const t = await getT("devsample");
  try {
    const [meta, data] = await Promise.all([apiFetch("/dev-sample/meta"), apiFetch(`/dev-sample/samples?${listQuery(q)}`)]);
    if (!meta.can?.print) return <p style={{ padding: 24, fontFamily: "Segoe UI, Arial, sans-serif" }}>{t("print.forbidden")}</p>;
    const want = String(q.cols ?? "").split(",").filter(Boolean);
    const byKey = new Map(meta.columns.filter((c) => c.access !== "none").map((c) => [c.key, c]));
    const columns = (want.length ? want : meta.columns.map((c) => c.key)).map((k) => byKey.get(k)).filter(Boolean);
    const picked = new Set(String(q.selected ?? "").split(",").filter(Boolean));
    const rows = picked.size ? data.rows.filter((r) => picked.has(r.id)) : data.rows;
    return (
      <PrintFrame title={t("print.title")} scale={orderSummaryScale(columns)}>
        <OrderSummaryPrint rows={rows} columns={columns} groups={meta.groups} totals={data.totals} heading="BUYER DEVELOPMENT SAMPLE STATUS" />
      </PrintFrame>
    );
  } catch (e) {
    return <p style={{ padding: 24, fontFamily: "Segoe UI, Arial, sans-serif" }}>{e?.message ?? "Error"}</p>;
  }
}
