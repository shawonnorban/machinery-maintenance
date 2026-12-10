import { NextResponse } from "next/server";

/**
 * Next.js 16 renamed `middleware.js` to `proxy.js`. This only checks that
 * the session cookie exists — a coarse, fast redirect so a signed-out visitor
 * never sees a flash of protected UI. It is not the authorization boundary:
 * every actual request still goes through `apiFetch` (src/lib/api-server.js)
 * to the Laravel API, which is the only place that decides what the token
 * may do (UI-DESIGN-SYSTEM.md §4 rule: "the frontend draws, the API decides").
 */
// /sw.js and /offline.html must stay reachable unauthenticated: a browser
// fetches the service worker directly (not through this app's session
// logic), and the offline fallback page's entire purpose is to render
// when nothing else can be reached — including a stale or expired
// session while offline, which is exactly when this redirect would
// otherwise fire. Chat's push worker and its notification icons likewise:
// a push arrives with every tab closed, and a worker script behind a
// redirect is refused outright.
const PUBLIC_PATHS = ["/login", "/sw.js", "/offline.html", "/chat-push-sw.js", "/chat-icon-192.png", "/chat-badge-96.png", "/chat-wallpaper.svg"];
const COOKIE_NAME = "annotech_session";
const PLATFORM_COOKIE_NAME = "annotech_platform_session";

/** A page opened from a notification: "<path>|<notice id>" (see below). */
const NOTICE_COOKIE = "notice_view";

export function proxy(request) {
  const { pathname } = request.nextUrl;

  // The platform console is a separate credential on a separate cookie
  // (`lib/platform-session.js`) — checked here against its own login page
  // rather than falling into the tenant check below, which would otherwise
  // redirect every unauthenticated platform visit to the customer's `/login`.
  if (pathname.startsWith("/platform") || pathname.startsWith("/api/platform-auth")) {
    const isPlatformPublic = pathname === "/platform/login" || pathname.startsWith("/api/platform-auth");

    if (isPlatformPublic || request.cookies.has(PLATFORM_COOKIE_NAME)) {
      return NextResponse.next();
    }

    return NextResponse.redirect(new URL("/platform/login", request.url));
  }

  const isPublic =
    PUBLIC_PATHS.some((path) => pathname === path) ||
    pathname.startsWith("/api/auth") ||
    // A Production Tracking TV opens its display link with no sign-in (AnnotechERP 30/04).
    pathname.startsWith("/tv/") ||
    pathname.startsWith("/_next") ||
    pathname === "/favicon.ico";

  if (isPublic) {
    return NextResponse.next();
  }

  const hasSession = request.cookies.has(COOKIE_NAME);

  if (!hasSession) {
    const loginUrl = new URL("/login", request.url);
    // The query kept too: a mailed link (/order-summary/list?f[serial_no][]=…) opens on its own orders after login.
    loginUrl.searchParams.set("from", pathname + request.nextUrl.search);
    return NextResponse.redirect(loginUrl);
  }

  // A page opened from a notification (?notice=<id>, user 2026-12-04): handed on as a header so every API read of
  // that page carries it (apiFetch) and the list there shows only the notification's own records. A header sent
  // by the browser itself is dropped, so only the address decides.
  // The address stays clean (user, 2026-12-08: no id in a URL): a page opened with ?notice=<id> is sent on to the
  // same address without it, the notice kept for that page in a short-lived cookie (NOTICE_COOKIE: "<path>|<id>",
  // 30 minutes) that the reads of that page — and only that page — carry; "Show all" (NoticeStrip) clears it.
  const forwarded = new Headers(request.headers);
  forwarded.delete("x-notice");
  const notice = request.nextUrl.searchParams.get("notice");
  if (notice && /^[0-9a-z]{26}$/i.test(notice) && request.method === "GET" && !pathname.startsWith("/api/")) {
    const clean = request.nextUrl.clone();
    clean.searchParams.delete("notice");
    const response = NextResponse.redirect(clean);
    response.cookies.set(NOTICE_COOKIE, `${pathname}|${notice}`, { path: "/", maxAge: 1800, sameSite: "lax" });
    return response;
  }
  if (notice && /^[0-9a-z]{26}$/i.test(notice)) forwarded.set("x-notice", notice);
  else {
    const [path, id] = (request.cookies.get(NOTICE_COOKIE)?.value ?? "").split("|");
    if (path === pathname && /^[0-9a-z]{26}$/i.test(id ?? "")) forwarded.set("x-notice", id);
  }

  return NextResponse.next({ request: { headers: forwarded } });
}

// The Order Summary Document upload stays out (2026-12-04): the proxy holds a request body in memory and cuts it
// at 10 MB, and a tech pack may be 250 MB. Its route handler checks the session itself. The same for a file
// attached to a mail (Mail, AnnotechERP 40: up to 150 MB).
export const config = {
  matcher: ["/((?!_next/static|_next/image|favicon.ico|api/order-summary/document-file|api/mail/uploads).*)"],
};
