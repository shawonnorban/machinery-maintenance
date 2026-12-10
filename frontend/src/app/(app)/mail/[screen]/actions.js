"use server";

import { revalidatePath } from "next/cache";
import { apiFetch } from "@/lib/api-server";
import { ApiError } from "@/lib/api-error";

/*
 * Mail (AnnotechERP 40) step 1: the Mail Server and Mailboxes lists added and
 * edited through the screen kit's dialogs, and the setup actions — test a
 * server, approve its certificates, test a mailbox, give it to people, add
 * many at once.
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
    await apiFetch(`/erp/${resource}`, { method: "POST", body: JSON.stringify(body(formData, booleans)) });
    revalidatePath("/mail", "layout");
    return { status: "success" };
  } catch (error) {
    return fail(error);
  }
}

async function updateResource(resource, booleans, id, previousState, formData) {
  try {
    await apiFetch(`/erp/${resource}/${id}`, { method: "PATCH", body: JSON.stringify(body(formData, booleans)) });
    revalidatePath("/mail", "layout");
    return { status: "success" };
  } catch (error) {
    return fail(error);
  }
}

async function call(method, url, payload) {
  try {
    const data = await apiFetch(`/mail${url}`, {
      method,
      ...(payload === undefined ? {} : { body: JSON.stringify(payload) }),
    });
    if (method !== "GET") revalidatePath("/mail", "layout");
    return { status: "ok", data };
  } catch (error) {
    return fail(error);
  }
}

const no = (value) => encodeURIComponent(value);

async function probeServer(id) {
  return call("POST", `/servers/${no(id)}/probe`, {});
}
async function trustServer(id, fingerprints) {
  return call("POST", `/servers/${no(id)}/trust`, fingerprints);
}
async function testMailbox(id) {
  return call("POST", `/mailboxes/${no(id)}/test`, {});
}
async function saveMailboxUsers(id, users) {
  return call("PUT", `/mailboxes/${no(id)}/users`, { users });
}
async function addManyMailboxes(payload) {
  return call("POST", "/mailboxes/bulk", payload);
}
async function syncMailbox(id, backfill = false) {
  return call("POST", `/mailboxes/${no(id)}/sync`, { backfill });
}

export { createResource, updateResource, probeServer, trustServer, testMailbox, saveMailboxUsers, addManyMailboxes, syncMailbox };
