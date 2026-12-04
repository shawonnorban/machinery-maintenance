import { getSessionToken } from "@/lib/session";
import { BASE_URL } from "@/lib/api-server";

/**
 * Order Summary → a Document file (user, 2026-12-04: up to 250 MB). The body
 * is streamed straight through to Laravel, never held here — and this path is
 * left out of proxy.js on purpose: the proxy keeps a request body in memory and
 * cuts it at 10 MB (Next 16's proxyClientMaxBodySize), which would break a big
 * tech pack and fill a small server's memory.
 */
export async function POST(request) {
  const token = await getSessionToken();
  if (!token) return Response.json({ message: "Unauthenticated." }, { status: 401 });

  const response = await fetch(`${BASE_URL}/order-summary/documents`, {
    method: "POST",
    headers: { Authorization: `Bearer ${token}`, Accept: "application/json", "Content-Type": request.headers.get("content-type") ?? "" },
    body: request.body,
    duplex: "half",
  });

  return new Response(response.body, { status: response.status, headers: { "Content-Type": response.headers.get("Content-Type") ?? "application/json" } });
}
