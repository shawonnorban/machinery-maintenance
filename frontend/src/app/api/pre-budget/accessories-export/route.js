import { getSessionToken } from "@/lib/session";
import { BASE_URL } from "@/lib/api-server";

/**
 * Pre-Budget → Accessories Budget → Excel: `?budget=PB-…` (every BOM of the
 * budget) and `&bom=PB-…-A1` (that BOM alone) passed on to
 * `BomApiController::export()`, and the .xlsx it writes streamed back as a download.
 */
export async function GET(request) {
  const token = await getSessionToken();
  if (!token) return Response.json({ message: "Unauthenticated." }, { status: 401 });

  const params = new URL(request.url).searchParams;
  const no = params.get("budget") ?? "";
  const bom = params.get("bom") ?? "";
  if (!/^PB-[A-Z0-9-]+$/.test(no) || (bom && !/^PB-[A-Z0-9-]+$/.test(bom))) return Response.json({ message: "Not found." }, { status: 404 });
  const query = bom ? `?bom=${encodeURIComponent(bom)}` : "";
  const response = await fetch(`${BASE_URL}/pre-budget/budgets/${encodeURIComponent(no)}/accessories/export${query}`, {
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
