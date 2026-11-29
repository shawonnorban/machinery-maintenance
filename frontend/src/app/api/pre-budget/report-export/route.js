import { getSessionToken } from "@/lib/session";
import { BASE_URL } from "@/lib/api-server";

/**
 * Pre-Budget → Reports → Excel (user, 2026-11-29): `?report=budget&view=…`
 * with the report's own filters passed on to `ReportApiController`, and the
 * .xlsx it writes streamed back as a download.
 */
const REPORTS = {
  budget: "/pre-budget/reports/budget/export",
  yarn: "/pre-budget/reports/yarn/export",
  short: "/pre-budget/reports/purchase/short/export",
  excess: "/pre-budget/reports/purchase/excess/export",
  accessories: "/pre-budget/reports/accessories/export",
  approval: "/pre-budget/reports/approval/export",
  monthly: "/pre-budget/reports/monthly/export",
  audit: "/pre-budget/reports/audit/export",
};
const KEYS = ["view", "status[]", "from", "to", "buyer", "factory", "item", "style", "job_no", "budget_no", "year", "subject", "kind", "user"];

export async function GET(request) {
  const token = await getSessionToken();
  if (!token) return Response.json({ message: "Unauthenticated." }, { status: 401 });

  const params = new URL(request.url).searchParams;
  const path = REPORTS[params.get("report") ?? ""];
  if (!path) return Response.json({ message: "Not found." }, { status: 404 });
  const pass = new URLSearchParams();
  for (const k of KEYS) for (const v of params.getAll(k)) pass.append(k, v);
  const response = await fetch(`${BASE_URL}${path}?${pass}`, {
    headers: { Authorization: `Bearer ${token}`, Accept: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet, application/json" },
    cache: "no-store",
  });
  if (!response.ok) {
    return new Response(await response.text(), { status: response.status, headers: { "Content-Type": response.headers.get("Content-Type") ?? "application/json" } });
  }
  const headers = new Headers({ "Content-Type": response.headers.get("Content-Type") ?? "application/octet-stream" });
  const disposition = response.headers.get("Content-Disposition");
  if (disposition) headers.set("Content-Disposition", disposition);

  return new Response(response.body, { status: 200, headers });
}
