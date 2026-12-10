import { clock12 } from "@/lib/clock";

/*
 * Transport's small shared pieces: how a time reads (dd/MM/yyyy hh:mm AM —
 * the system's day format and 12-hour clock), money, and the state colours
 * the request, trip and schedule screens share.
 */

/** "2026-12-05T08:30" → "05/12/2026 08:30 AM"; a bare day → "05/12/2026". */
function when(value) {
  if (!value) return "";
  const m = String(value).match(/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}:\d{2}))?/);
  if (!m) return String(value);
  return `${m[3]}/${m[2]}/${m[1]}${m[4] ? ` ${clock12(m[4])}` : ""}`;
}

/** Just the time of "2026-12-05T08:30": "08:30 AM". */
function hm(value) {
  const m = String(value ?? "").match(/[T ](\d{2}:\d{2})/);
  return m ? clock12(m[1]) : "";
}

const money = (value) => Number(value ?? 0).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const REQUEST_TONES = { PENDING: "warning", ASSIGNED: "info", IN_PROGRESS: "info", COMPLETED: "success", REJECTED: "danger", CANCELLED: "muted", NO_SHOW: "muted" };
const TRIP_TONES = { SCHEDULED: "info", STARTED: "warning", COMPLETED: "success", CANCELLED: "muted" };

/** A local "YYYY-MM-DDTHH:mm" for now + `hours`, for the forms' defaults. */
function localNow(hours = 0) {
  const d = new Date(Date.now() + hours * 3600000);
  const pad = (n) => String(n).padStart(2, "0");
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

export { when, hm, money, REQUEST_TONES, TRIP_TONES, localNow };
