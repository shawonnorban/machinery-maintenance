"use server";

import { apiFetch } from "@/lib/api-server";
import { ApiError } from "@/lib/api-error";

/*
 * Lookup Table Master (AnnotechERP 02/01). Every change answers with the
 * lists and the open list as they now are: the first change to a starting
 * (shared) list gives the company its own copy with new ids, so the page
 * never goes on with the old ones. A list is named by its code for the same reason.
 */

/** The lists and the one open; the page itself reads it too (a refusal there is the page's own). */
async function readLookups(code) {
  const tables = await apiFetch("/access/lookups");
  const chosen = tables.find((x) => x.code === code) ?? tables[0] ?? null;
  const detail = chosen ? await apiFetch(`/access/lookups/${chosen.id}/values`) : null;
  return { status: "success", tables, code: chosen?.code ?? null, values: detail?.values ?? [] };
}

function refused(error) {
  if (!(error instanceof ApiError)) throw error;
  return { status: "error", message: (error.errors ? Object.values(error.errors)[0]?.[0] : null) ?? error.message };
}

async function run(code, work) {
  try {
    const next = await work();
    return await readLookups(typeof next === "string" ? next : code);
  } catch (error) {
    return refused(error);
  }
}

const send = (path, method, body) => apiFetch(path, { method, ...(body ? { body: JSON.stringify(body) } : {}) });

/** Another list opened: its values alone, the lists on the left stay as read. */
async function openLookup(id) {
  try {
    const { table, values } = await apiFetch(`/access/lookups/${id}/values`);
    return { status: "success", code: table.code, values };
  } catch (error) {
    return refused(error);
  }
}

/** A value added (no id) or changed. A change sends the whole row: the API takes a missing order as 0. */
async function saveLookupValue(code, tableId, id, value) {
  return run(code, async () => {
    await send(`/access/lookups/${tableId}/values${id ? `/${id}` : ""}`, id ? "PATCH" : "POST", value);
  });
}

async function deleteLookupValue(code, tableId, id) {
  return run(code, async () => {
    await send(`/access/lookups/${tableId}/values/${id}`, "DELETE");
  });
}

/** A list made (no id) — it is opened — or its name, note and status changed. */
async function saveLookupTable(code, id, table) {
  return run(code, async () => {
    const saved = await send(`/access/lookups${id ? `/${id}` : ""}`, id ? "PATCH" : "POST", table);
    return saved.code;
  });
}

/** The company's own list deleted; of a copy, the starting list comes back under the same code. */
async function deleteLookupTable(code, id) {
  return run(code, async () => {
    await send(`/access/lookups/${id}`, "DELETE");
  });
}

export { readLookups, openLookup, saveLookupValue, deleteLookupValue, saveLookupTable, deleteLookupTable };
