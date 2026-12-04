import { NextResponse } from "next/server";
import { getSessionToken } from "@/lib/session";
import { BASE_URL } from "@/lib/api-server";

/**
 * A file shown in the browser rather than saved (user, 2026-12-04: an order's
 * Document "Open" downloaded the PDF). Laravel's `/files/{id}/view` answers
 * the bytes inline on the session's own token — no signed redirect — and they
 * are streamed straight through (a tech pack may be big), on this app's own
 * origin, as the download route does. A PDF or a picture then opens in the
 * tab; a type the browser cannot show (Word, Excel, an e-mail) is saved by it
 * anyway, so the dialog offers those as a download.
 */
export async function GET(request, { params }) {
  const { fileId } = await params;
  const token = await getSessionToken();
  if (!token) return NextResponse.json({ message: "Unauthenticated." }, { status: 401 });

  const fileResponse = await fetch(`${BASE_URL}/files/${encodeURIComponent(fileId)}/view`, {
    headers: { Accept: "application/json", Authorization: `Bearer ${token}` },
  });
  if (!fileResponse.ok || !fileResponse.body) {
    return NextResponse.json({ message: "File not available" }, { status: fileResponse.status || 404 });
  }

  const contentType = fileResponse.headers.get("content-type");
  const headers = {
    "Cache-Control": contentType?.startsWith("image/") ? "private, max-age=604800, immutable" : "private, max-age=0, no-store",
    "X-Content-Type-Options": "nosniff",
  };
  for (const name of ["content-type", "content-length", "content-disposition"]) {
    const value = fileResponse.headers.get(name);
    if (value) headers[name] = value;
  }

  return new NextResponse(fileResponse.body, { status: 200, headers });
}
