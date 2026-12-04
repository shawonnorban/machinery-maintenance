/**
 * The page-wide "Please Wait......" (components/layout/busy-overlay.jsx)
 * shows while a page is being fetched or a server action runs. A call made in
 * the background — the bell reading its notices, a check while the user types
 * — is not an action the user is waiting on: wrapped in `quiet`, it never
 * brings the overlay up.
 */
export async function quiet(fn) {
  if (typeof window === "undefined") return fn();
  window.__busyQuiet = (window.__busyQuiet ?? 0) + 1;
  try {
    return await fn();
  } finally {
    window.__busyQuiet = Math.max(0, (window.__busyQuiet ?? 1) - 1);
  }
}
