"use client";

import { useEffect, useState } from "react";

/** How long a request may take before the overlay shows (a quick one never flashes it). */
const SHOW_AFTER_MS = 300;
/** The dots count up to this many, then start again. */
const DOTS = 6;

/**
 * "Please Wait......" over the whole page (user, 2026-12-04: on a slow server
 * a click seemed to do nothing). It watches the browser's own requests: a page
 * Next.js fetches on a link or a filter (the `RSC` request, prefetches left
 * out) and a server action (`Next-Action`: a save, a delete). Once one has
 * run past a moment the overlay shows, its dots counting up so the page is
 * plainly at work, and it goes when the last one is done. It also holds off
 * a second click while a save is under way. Background calls wrapped in
 * `quiet` (lib/busy.js) never show it.
 */
export function BusyOverlay() {
  const [busy, setBusy] = useState(false);
  const [dots, setDots] = useState(1);

  useEffect(() => {
    if (window.__busyPatched) return undefined;
    window.__busyPatched = true;
    const original = window.fetch;
    let pending = 0;
    let timer = null;
    const update = () => {
      if (pending > 0 && timer === null) {
        timer = setTimeout(() => {
          timer = null;
          if (pending > 0) {
            setDots(1);
            setBusy(true);
          }
        }, SHOW_AFTER_MS);
      } else if (pending === 0) {
        clearTimeout(timer);
        timer = null;
        setBusy(false);
      }
    };
    const header = (init, input, name) => {
      const h = init?.headers ?? (input instanceof Request ? input.headers : null);
      if (!h) return null;
      if (h instanceof Headers) return h.get(name);
      if (Array.isArray(h)) return h.find(([k]) => k.toLowerCase() === name.toLowerCase())?.[1] ?? null;
      const key = Object.keys(h).find((k) => k.toLowerCase() === name.toLowerCase());
      return key ? h[key] : null;
    };
    window.fetch = function busyFetch(input, init) {
      const page = header(init, input, "RSC") === "1" && !header(init, input, "Next-Router-Prefetch");
      const action = Boolean(header(init, input, "Next-Action"));
      if ((!page && !action) || (window.__busyQuiet ?? 0) > 0) return original.call(this, input, init);
      pending++;
      update();
      const done = () => {
        pending = Math.max(0, pending - 1);
        update();
      };
      return original.call(this, input, init).then(
        (res) => {
          // A page streams in after its first bytes: the overlay stays until the whole answer is in (read from a copy).
          if (res.body) res.clone().arrayBuffer().then(done, done);
          else done();
          return res;
        },
        (err) => {
          done();
          throw err;
        },
      );
    };
    return () => {
      window.fetch = original;
      window.__busyPatched = false;
      clearTimeout(timer);
    };
  }, []);

  useEffect(() => {
    if (!busy) return undefined;
    const id = setInterval(() => setDots((d) => (d % DOTS) + 1), 300);
    return () => clearInterval(id);
  }, [busy]);

  if (!busy) return null;
  return (
    <div className="fixed inset-0 z-[200] flex items-center justify-center bg-black/25" role="status" aria-live="polite">
      <div className="flex items-center gap-3 rounded-lg border border-border bg-surface px-6 py-4 shadow-xl">
        <span className="size-5 animate-spin rounded-full border-2 border-brand border-t-transparent" aria-hidden />
        <span className="text-base font-semibold text-foreground">
          Please Wait
          <span className="inline-block w-[3.2em] text-left tabular-nums">{".".repeat(dots)}</span>
        </span>
      </div>
    </div>
  );
}
