import { getSessionToken } from "@/lib/session";
import { BASE_URL } from "@/lib/api-server";

/**
 * Mail (AnnotechERP 40, step 4): a file attached while writing a mail, up to
 * 150 MB, streamed straight through to Laravel and never held here. Left out
 * of proxy.js like the Order Summary Document upload: the proxy keeps a body
 * in memory and cuts it at 10 MB. The session is checked here instead.
 */
export async function POST(request) {
  const token = await getSessionToken();
  if (!token) return Response.json({ message: "Unauthenticated." }, { status: 401 });

  const response = await fetch(`${BASE_URL}/mail/uploads`, {
    method: "POST",
    headers: { Authorization: `Bearer ${token}`, Accept: "application/json", "Content-Type": request.headers.get("content-type") ?? "" },
    body: request.body,
    duplex: "half",
  });

  return new Response(response.body, { status: response.status, headers: { "Content-Type": response.headers.get("Content-Type") ?? "application/json" } });
}
