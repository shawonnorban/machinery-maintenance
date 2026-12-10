import { getSessionToken } from "@/lib/session";
import { BASE_URL } from "@/lib/api-server";

/**
 * Post-Budget → Pre vs Post → Excel / PDF (step 5): `?format=excel|pdf` with
 * the report's own filters passed on to `ReportApiController::compareExcel()`
 * / `comparePdf()`, and the file streamed back (the PDF opens in the browser
 * to print or save).
 */
const KEYS = ["view", "head", "from", "to", "buyer", "q", "pre"];

export async function GET(request) {
  const token = await getSessionToken();
  if (!token) return Response.json({ message: "Unauthenticated." }, { status: 401 });

  const params = new URL(request.url).searchParams;
  const format = params.get("format") === "pdf" ? "pdf" : "excel";
  const pass = new URLSearchParams();
  for (const k of KEYS) for (const v of params.getAll(k)) pass.append(k, v);
  const response = await fetch(`${BASE_URL}/post-budget/reports/compare/${format}?${pass}`, {
    headers: { Authorization: `Bearer ${token}`, Accept: format === "pdf" ? "application/pdf, application/json" : "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet, application/json" },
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
