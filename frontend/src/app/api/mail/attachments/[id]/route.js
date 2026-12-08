import { getSessionToken } from "@/lib/session";
import { BASE_URL } from "@/lib/api-server";

/**
 * Mail (AnnotechERP 40, step 3): one attachment, streamed from Laravel with
 * the signed-in person's token — a 48 MB file never sits in a server action.
 * `?inline=1` asks to show a picture or PDF in the browser; Laravel decides
 * (anything else always comes as a download) and sends its own headers on.
 */
export async function GET(request, { params }) {
  const token = await getSessionToken();
  if (!token) return Response.json({ message: "Unauthenticated." }, { status: 401 });
  const { id } = await params;
  const inline = new URL(request.url).searchParams.get("inline") === "1" ? "?inline=1" : "";

  const response = await fetch(`${BASE_URL}/mail/attachments/${encodeURIComponent(id)}${inline}`, {
    headers: { Authorization: `Bearer ${token}`, Accept: "*/*" },
  });
  const headers = new Headers();
  for (const name of ["Content-Type", "Content-Disposition", "Content-Length", "X-Content-Type-Options", "Content-Security-Policy", "Cache-Control"]) {
    const value = response.headers.get(name);
    if (value) headers.set(name, value);
  }

  return new Response(response.body, { status: response.status, headers });
}
