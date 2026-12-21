"use client";

/*
 * Mail (AnnotechERP 40, 2026-12-21): the mail screen's reads, through the
 * /api/mail/messages route handlers instead of server actions — actions run
 * one at a time, and the PC copy's batches made every folder click wait.
 * Same answers as the actions: { status: "ok", data } | { status: "error" }.
 * A request that never reaches the server throws a TypeError, which reach()
 * takes as offline, as it did for the actions.
 */

const qs = (query) => {
  const q = new URLSearchParams(
    Object.entries(query ?? {}).filter(
      ([, v]) => v !== undefined && v !== null && v !== "",
    ),
  );
  return q.size ? `?${q}` : "";
};

async function ask(url, init) {
  const res = await fetch(url, { cache: "no-store", ...init });
  const body = await res.json().catch(() => null);
  return (
    body ?? {
      status: "error",
      message: res.statusText || "Request failed",
      errors: {},
    }
  );
}

/** A page of mails. */
function mailMessages(query) {
  return ask(`/api/mail/messages${qs(query)}`);
}

/** One mail; `body: false` brings only what changes (read, flag, levels, links) when the PC has the text. */
function mailMessage(id, { images = false, read = true, body = true } = {}) {
  return ask(
    `/api/mail/messages/${encodeURIComponent(id)}${qs({ images: images ? 1 : undefined, read: read ? undefined : 0, body: body ? undefined : 0 })}`,
  );
}

/** Many mails' text at once (up to 25), not marked read — for keeping them on this PC. */
function mailBodies(ids) {
  return ask("/api/mail/messages/bodies", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ ids }),
  });
}

export { mailMessages, mailMessage, mailBodies };
