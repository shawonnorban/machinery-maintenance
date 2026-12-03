"use server";

import { revalidatePath } from "next/cache";
import { apiFetch } from "@/lib/api-server";
import { ApiError } from "@/lib/api-error";

/*
 * Transport (AnnotechERP 39): the fleet lists added and edited through the
 * screen kit's dialogs, and the maintenance bills read in place.
 */

function fail(error) {
  if (error instanceof ApiError) {
    return { status: "error", message: error.message, errors: error.errors };
  }
  throw error;
}

function body(formData, booleans) {
  const out = {};
  for (const [key, value] of formData.entries())
    if (key !== "__intent") out[key] = value === "" ? null : value;
  for (const key of booleans)
    if (formData.has(key)) out[key] = formData.get(key) === "1";
  return out;
}

async function createResource(resource, booleans, previousState, formData) {
  try {
    await apiFetch(`/erp/${resource}`, {
      method: "POST",
      body: JSON.stringify(body(formData, booleans)),
    });
    revalidatePath("/transport", "layout");
    return { status: "success" };
  } catch (error) {
    return fail(error);
  }
}

async function updateResource(resource, booleans, id, previousState, formData) {
  try {
    await apiFetch(`/erp/${resource}/${id}`, {
      method: "PATCH",
      body: JSON.stringify(body(formData, booleans)),
    });
    revalidatePath("/transport", "layout");
    return { status: "success" };
  } catch (error) {
    return fail(error);
  }
}

/** Maintenance Bills: the list by vehicle, dates and a search, and one bill with its lines. */
async function bills(filters) {
  const query = new URLSearchParams(
    Object.entries(filters ?? {}).filter(([, v]) => v),
  );
  try {
    return {
      status: "ok",
      data: await apiFetch(`/transport/maintenance-bills?${query}`),
    };
  } catch (error) {
    return fail(error);
  }
}

/** Filters as a query: a list goes as `key[]` once per value (the bills' multi-select dropdowns). */
function billQuery(values) {
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(values ?? {})) {
    if (Array.isArray(value)) value.forEach((v) => query.append(`${key}[]`, v));
    else if (value) query.append(key, value);
  }
  return query;
}

/** The bills grouped by registration no, vehicle (name) or workshop, under the same filters. */
async function billSummary(by, filters) {
  const query = billQuery({ by, ...(filters ?? {}) });
  try {
    return {
      status: "ok",
      data: await apiFetch(`/transport/maintenance-bills/summary?${query}`),
    };
  } catch (error) {
    return fail(error);
  }
}

/** One vehicle's maintenance statement (Transport's own workbook layout), under the same filters. */
async function billStatement(vehicle, filters) {
  const query = billQuery({ vehicle, ...(filters ?? {}) });
  try {
    return {
      status: "ok",
      data: await apiFetch(`/transport/maintenance-bills/statement?${query}`),
    };
  } catch (error) {
    return fail(error);
  }
}

async function bill(id) {
  try {
    return {
      status: "ok",
      data: await apiFetch(
        `/transport/maintenance-bills/${encodeURIComponent(id)}`,
      ),
    };
  } catch (error) {
    return fail(error);
  }
}

/** Bills posted to Accounts (2026-12-03): post ticked bills (a posting list), undo one, its history, the posting lists. */
async function billsPost(payload) {
  return call("POST", "/maintenance-bills/post", payload);
}
async function billPostingUndo(id, reason) {
  return call("POST", `/maintenance-bills/${encodeURIComponent(id)}/undo`, { reason });
}
async function billPostingHistory(id) {
  return call("GET", `/maintenance-bills/${encodeURIComponent(id)}/posting`);
}
async function billPostings() {
  return call("GET", "/maintenance-bills/postings");
}
async function billPostingShow(no) {
  return call("GET", `/maintenance-bills/postings/${encodeURIComponent(no)}`);
}

/** Corrections (2026-12-03): a record's log; edit or cancel while still Transport's; take a hand-over back. */
async function correctionHistory(entity, id) {
  return call("GET", `/corrections/${entity}/${encodeURIComponent(id)}`);
}
async function billEdit(id, payload) {
  return call("PATCH", `/maintenance-bills/${encodeURIComponent(id)}`, payload);
}
async function billCancel(id, reason) {
  return call("POST", `/maintenance-bills/${encodeURIComponent(id)}/cancel`, { reason });
}
async function jobEdit(no, payload) {
  return call("PATCH", `/maintenance/${encodeURIComponent(no)}`, payload);
}
async function jobCancel(no, reason) {
  return call("POST", `/maintenance/${encodeURIComponent(no)}/cancel`, { reason });
}
async function tripCorrect(no, payload) {
  return call("PATCH", `/trips/${encodeURIComponent(no)}/correct`, payload);
}
async function dutyCorrect(id, payload) {
  return call("PATCH", `/duties/${encodeURIComponent(id)}/correct`, payload);
}
async function rentalBillReopen(no, reason) {
  return call("POST", `/rental-bills/${encodeURIComponent(no)}/reopen`, { reason });
}
async function driverPayReopen(id, reason) {
  return call("POST", `/driver-pay/${encodeURIComponent(id)}/reopen`, { reason });
}
async function advanceReopen(no, reason) {
  return call("POST", `/advances/${encodeURIComponent(no)}/reopen`, { reason });
}

/** Step 2: one call to the Transport API, answered as {status: "ok", data} or the error. */
async function call(method, url, payload) {
  try {
    const data = await apiFetch(`/transport${url}`, {
      method,
      ...(payload === undefined ? {} : { body: JSON.stringify(payload) }),
    });
    if (method !== "GET") revalidatePath("/transport", "layout");
    return { status: "ok", data };
  } catch (error) {
    return fail(error);
  }
}

const qs = (query) => {
  const q = new URLSearchParams(Object.entries(query ?? {}).filter(([, v]) => v !== undefined && v !== null && v !== ""));
  return q.size ? `?${q}` : "";
};
const no = (value) => encodeURIComponent(value);

/** New Request: the form posts here; the requester lands on My Requests. */
async function createRequest(previousState, formData) {
  const result = await call("POST", "/requests", body(formData, []));
  return result.status === "ok" ? { status: "success" } : result;
}

async function requestsList(scope, filters) {
  return call("GET", `/requests${qs({ scope, ...filters })}`);
}
async function cancelRequest(requestNo, reason) {
  return call("POST", `/requests/${no(requestNo)}/cancel`, { reason });
}
async function rejectRequest(requestNo, reason) {
  return call("POST", `/requests/${no(requestNo)}/reject`, { reason });
}
async function tripCheck(params) {
  return call("GET", `/trips/check${qs(params)}`);
}
async function assignTrip(payload) {
  return call("POST", "/trips", payload);
}
async function updateTrip(tripNo, payload) {
  return call("PATCH", `/trips/${no(tripNo)}`, payload);
}
async function tripsList(filters) {
  return call("GET", `/trips${qs(filters)}`);
}
async function tripShow(tripNo) {
  return call("GET", `/trips/${no(tripNo)}`);
}
async function tripStep(tripNo, step, payload) {
  return call("POST", `/trips/${no(tripNo)}/${step}`, payload ?? {});
}
async function tripNoShow(tripNo, requestNo) {
  return call("POST", `/trips/${no(tripNo)}/no-show/${no(requestNo)}`, {});
}
async function tripExpense(tripNo, payload) {
  return call("POST", `/trips/${no(tripNo)}/expenses`, payload);
}
async function tripExpenseRemove(tripNo, id) {
  return call("DELETE", `/trips/${no(tripNo)}/expenses/${no(id)}`);
}
async function schedule(date) {
  return call("GET", `/schedule${qs({ date })}`);
}
/** Daily Duty: a rental vehicle's day, begun and ended with the odometer and its photo. */
async function duties(date) {
  return call("GET", `/duties${qs({ date })}`);
}
async function dutyStart(payload) {
  return call("POST", "/duties", payload);
}
async function dutyEnd(id, payload) {
  return call("POST", `/duties/${no(id)}/end`, payload);
}
/** Step 3 — costs: maintenance jobs, rental vendors' monthly bills and drivers' monthly pay. */
/** Fuel: the list, and a fill saved new or corrected (the screen kit's resource). */
async function fuelList() {
  try {
    return { status: "ok", data: await apiFetch("/erp/transport-fuel") };
  } catch (error) {
    return fail(error);
  }
}
async function fuelSave(id, payload) {
  try {
    const data = await apiFetch(id ? `/erp/transport-fuel/${no(id)}` : "/erp/transport-fuel", { method: id ? "PATCH" : "POST", body: JSON.stringify(payload) });
    revalidatePath("/transport", "layout");
    return { status: "ok", data };
  } catch (error) {
    return fail(error);
  }
}
/** Workshops: merge a variant into the right one. */
async function workshopMerge(id, into) {
  return call("POST", `/workshops/${no(id)}/merge`, { into });
}

async function maintenanceList(status) {
  return call("GET", `/maintenance${qs({ status })}`);
}
async function maintenanceShow(jobNo) {
  return call("GET", `/maintenance/${no(jobNo)}`);
}
async function maintenanceOpen(payload) {
  return call("POST", "/maintenance", payload);
}
async function maintenanceClose(jobNo, payload) {
  return call("POST", `/maintenance/${no(jobNo)}/close`, payload);
}
async function rentalBills(month) {
  return call("GET", `/rental-bills${qs({ month })}`);
}
async function rentalBillsGenerate(month) {
  return call("POST", `/rental-bills/generate${qs({ month })}`, {});
}
async function rentalBillUpdate(billNo, payload) {
  return call("PATCH", `/rental-bills/${no(billNo)}`, payload);
}
async function rentalBillStep(billNo, step, payload) {
  return call("POST", `/rental-bills/${no(billNo)}/${step}`, payload ?? {});
}
async function driverPay(month) {
  return call("GET", `/driver-pay${qs({ month })}`);
}
async function driverPayGenerate(month) {
  return call("POST", `/driver-pay/generate${qs({ month })}`, {});
}
async function driverPayroll(month) {
  return call("POST", `/driver-pay/payroll${qs({ month })}`, {});
}
async function driverPayStep(id, step, payload) {
  return call("POST", `/driver-pay/${no(id)}/${step}`, payload ?? {});
}

/** Cash advances: given, the fills and trip expenses paid from them ticked, other spending, settled. */
async function advances(status) {
  return call("GET", `/advances${qs({ status })}`);
}
async function advanceShow(advanceNo) {
  return call("GET", `/advances/${no(advanceNo)}`);
}
async function advanceGive(payload) {
  return call("POST", "/advances", payload);
}
async function advanceSave(advanceNo, payload) {
  return call("PUT", `/advances/${no(advanceNo)}/items`, payload);
}
async function advanceLine(advanceNo, payload) {
  return call("POST", `/advances/${no(advanceNo)}/lines`, payload);
}
async function advanceLineRemove(advanceNo, id) {
  return call("DELETE", `/advances/${no(advanceNo)}/lines/${no(id)}`);
}
async function advanceSettle(advanceNo, payload) {
  return call("POST", `/advances/${no(advanceNo)}/settle`, payload);
}
/** Odometer changes: written, then approved or turned down. */
async function meterChanges() {
  return call("GET", "/meter-changes");
}
async function meterChangeSave(payload) {
  return call("POST", "/meter-changes", payload);
}
async function meterChangeStep(id, step, payload) {
  return call("POST", `/meter-changes/${no(id)}/${step}`, payload ?? {});
}

/** Step 5 — reports: costs, fuel, drivers, departments over a span. */
async function report(kind, params) {
  return call("GET", `/reports/${kind}${qs(params)}`);
}

/** Drivers → Photos: his photo and his licence's. */
async function driverPhotos(id, payload) {
  try {
    await apiFetch(`/erp/transport-drivers/${no(id)}`, { method: "PATCH", body: JSON.stringify(payload) });
    revalidatePath("/transport", "layout");
    return { status: "ok" };
  } catch (error) {
    return fail(error);
  }
}

/** Drivers → App PIN: give a driver the app with a PIN, or take it away (step 4). */
async function driverAppPin(previousState, formData) {
  const id = formData.get("driver_id");
  const result = formData.get("what") === "TAKE" ? await call("DELETE", `/drivers/${no(id)}/app-pin`) : await call("POST", `/drivers/${no(id)}/app-pin`, { pin: formData.get("pin") });
  return result.status === "ok" ? { status: "success" } : result;
}

export {
  createResource,
  updateResource,
  bills,
  bill,
  billSummary,
  billStatement,
  billsPost,
  billPostingUndo,
  billPostingHistory,
  billPostings,
  billPostingShow,
  correctionHistory,
  billEdit,
  billCancel,
  jobEdit,
  jobCancel,
  tripCorrect,
  dutyCorrect,
  rentalBillReopen,
  driverPayReopen,
  advanceReopen,
  createRequest,
  requestsList,
  cancelRequest,
  rejectRequest,
  tripCheck,
  assignTrip,
  updateTrip,
  tripsList,
  tripShow,
  tripStep,
  tripNoShow,
  tripExpense,
  tripExpenseRemove,
  schedule,
  duties,
  dutyStart,
  dutyEnd,
  fuelList,
  fuelSave,
  workshopMerge,
  maintenanceList,
  maintenanceShow,
  maintenanceOpen,
  maintenanceClose,
  rentalBills,
  rentalBillsGenerate,
  rentalBillUpdate,
  rentalBillStep,
  driverPay,
  driverPayGenerate,
  driverPayStep,
  advances,
  advanceShow,
  advanceGive,
  advanceSave,
  advanceLine,
  advanceLineRemove,
  advanceSettle,
  meterChanges,
  meterChangeSave,
  meterChangeStep,
  report,
  driverPayroll,
  driverAppPin,
  driverPhotos,
};
