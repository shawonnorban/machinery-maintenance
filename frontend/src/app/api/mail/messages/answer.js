import { apiFetch } from "@/lib/api-server";
import { ApiError } from "@/lib/api-error";

/**
 * Mail (AnnotechERP 40, 2026-12-21): reading mail goes through route
 * handlers, not server actions. Next.js runs a page's server actions one at
 * a time, so while the PC copy brought 500-row lists and 20-mail batches, a
 * click on Sent Items or Deleted Items waited behind them ("লোডিং দেখায় এবং
 * সময় নেয়"). Route handlers run side by side. The answer keeps the actions'
 * shape: { status: "ok", data } or { status: "error", message, errors }.
 */
export async function answer(path, options) {
  try {
    return Response.json({
      status: "ok",
      data: await apiFetch(`/mail${path}`, options),
    });
  } catch (error) {
    if (error instanceof ApiError)
      return Response.json({
        status: "error",
        message: error.message,
        errors: error.errors,
      });
    throw error;
  }
}
