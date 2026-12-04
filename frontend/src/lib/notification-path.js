/**
 * `action_url` is generated server-side via `route('app.breakdowns.show', ...)`
 * (`NotificationDispatcher`/`MaintenanceNotifier`) — an absolute URL to the
 * still-live Blade app's own `/app/...` route, not this one. Following it
 * as-is would leave the SPA and send the browser to the other application
 * entirely. Stripped down to a same-app path: the leading `/app` segment
 * dropped, matching every route this Next.js build has ported using the
 * same path shape as its Blade counterpart.
 */
function toAppPath(actionUrl) {
  if (!actionUrl) return null;

  try {
    // Absolute (Laravel's `route()` output) or already a path — most newer
    // notices carry "/export-statement/list" and the like (user, 2026-12-04:
    // a bell click on one of those opened the notifications page, because a
    // bare path made `new URL` throw). A fixed base reads both, with no
    // `window` to trip up the server render pass; the query and the #part
    // stay, they pick the row or the filter the notice is about.
    const { pathname, search, hash } = new URL(String(actionUrl), "http://app.local");
    return (pathname.replace(/^\/app(\/|$)/, "/") || "/") + search + hash;
  } catch {
    return null;
  }
}

/**
 * Where a notification opens (user, 2026-12-04: only what it is about). Its
 * link carries `?notice=<id>` when the list should narrow to its rows; an
 * older notice about one record whose link opens a whole list (no query, no
 * record in the path) gets the same `notice` here, and the list narrows to
 * that record (the API reads the notice's entity).
 */
function noticeHref(notification) {
  const path = toAppPath(notification?.action_url);
  if (!path) return null;
  const entity = notification.entity_id ? String(notification.entity_id).trim() : "";
  if (!entity || path.includes("?") || path.includes(entity)) return path;
  return `${path}?notice=${notification.id}`;
}

export { toAppPath, noticeHref };
