import { getSessionToken } from "@/lib/session";
import { BASE_URL } from "@/lib/api-server";

/**
 * Dev Sample Status → Excel (user, 2026-11-29): the list (`kind=list`, its
 * filters, shown columns and ticked rows) or the Pivot Report
 * (`kind=report`, season / buyer / levels), passed on to the API and the
 * .xlsx it writes streamed back as a download.
 */
const PATHS = { list: "/dev-sample/samples/export", report: "/dev-sample/report/export" };

export async function GET(request) {
  const token = await getSessionToken();
  if (!token) return Response.json({ message: "Unauthenticated." }, { status: 401 });

  const params = new URL(request.url).searchParams;
  const path = PATHS[params.get("kind") ?? "list"];
  if (!path) return Response.json({ message: "Not found." }, { status: 404 });
  params.delete("kind");
  const response = await fetch(`${BASE_URL}${path}?${params}`, {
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
