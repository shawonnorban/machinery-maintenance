"use client";

import { useSyncExternalStore } from "react";
import { quiet } from "@/lib/busy";

/**
 * Mail (AnnotechERP 40, step 5): what the mail screen keeps in this browser so
 * an open Mail tab goes on working when the connection drops (plan §3.2).
 *
 * - lists:    each folder's / level's last 30 days of rows (at least the newest 20);
 * - messages: every mail opened here, whole (the cleaned HTML the server sent);
 * - files:    attachments opened here (up to 10 MB) or kept on purpose, with a
 *             500 MB cap per browser, the least recently used going first;
 * - pending:  mails written while offline — drafts kept here and mails waiting
 *             to be sent, which go to the server as soon as it answers again;
 * - meta:     whose all this is.
 *
 * It belongs to one person: opened for somebody else, everything is wiped
 * first, and signing out wipes it too. No page HTML is ever stored (the
 * service worker's rule, public/sw.js) — only the data the page drew itself.
 */
const DB_NAME = "annotech-mail";
const STORES = { meta: "key", lists: "key", messages: "id", files: "id", pending: "key" };
export const LIST_DAYS = 30;
export const LIST_MIN = 20;
export const MESSAGE_CAP = 1000;
export const FILE_CAP = 500 * 1048576;
export const AUTO_FILE = 10 * 1048576;

let dbPromise = null;

function openDb() {
  if (typeof indexedDB === "undefined") return Promise.reject(new Error("no indexedDB"));
  dbPromise ??= new Promise((resolve, reject) => {
    const request = indexedDB.open(DB_NAME, 1);
    request.onupgradeneeded = () => {
      for (const [name, keyPath] of Object.entries(STORES)) {
        if (!request.result.objectStoreNames.contains(name)) request.result.createObjectStore(name, { keyPath });
      }
    };
    request.onsuccess = () => {
      const db = request.result;
      db.onversionchange = () => {
        db.close();
        dbPromise = null;
      };
      resolve(db);
    };
    request.onerror = () => {
      dbPromise = null;
      reject(request.error);
    };
  });
  return dbPromise;
}

/** One request in one store; resolves with its result once the transaction is done. */
async function raw(store, mode, fn) {
  const db = await openDb();
  return new Promise((resolve, reject) => {
    const tx = db.transaction(store, mode);
    const request = fn(tx.objectStore(store));
    tx.oncomplete = () => resolve(request?.result);
    tx.onerror = () => reject(tx.error);
    tx.onabort = () => reject(tx.error);
  });
}
// Every read and write waits until the store is known to be this person's (claimMailOffline).
let gate = Promise.resolve();
async function run(store, mode, fn) {
  await gate;
  return raw(store, mode, fn);
}
const get = (store, key) => run(store, "readonly", (s) => s.get(key));
const put = (store, value) => run(store, "readwrite", (s) => s.put(value));
const del = (store, key) => run(store, "readwrite", (s) => s.delete(key));
const all = (store) => run(store, "readonly", (s) => s.getAll());

/** Never let the browser's storage break the screen: a failed read is "nothing kept". */
async function soft(fn, fallback = null) {
  try {
    return await fn();
  } catch {
    return fallback;
  }
}

// ---- whose -------------------------------------------------------------

/** Wipes everything kept here (sign out, or somebody else opening Mail in this browser). */
export async function wipeMailOffline() {
  await soft(async () => {
    for (const name of Object.keys(STORES)) await raw(name, "readwrite", (s) => s.clear());
  });
}

/** Makes the store this person's: a different owner's data is wiped first. */
export function claimMailOffline(owner) {
  if (!owner) return gate;
  gate = soft(async () => {
    const row = await raw("meta", "readonly", (s) => s.get("owner"));
    if (row && row.value !== owner) await wipeMailOffline();
    if (!row || row.value !== owner) await raw("meta", "readwrite", (s) => s.put({ key: "owner", value: owner }));
  });
  return gate;
}

// ---- workspace and lists -----------------------------------------------

/** Small things worth keeping (the signatures a new mail or a reply starts with). */
export const saveMeta = (key, value) => soft(() => put("meta", { key: `x:${key}`, value }));
export const readMeta = (key) => soft(async () => (await get("meta", `x:${key}`))?.value ?? null);

export const saveWorkspace = (ws) => soft(() => put("meta", { key: "workspace", value: ws, saved_at: new Date().toISOString() }));
export const readWorkspace = () => soft(async () => (await get("meta", "workspace")) ?? null);

/** The list a view and filter show: "folder:<id>:all", "level:<id>:unread", "inbox::all" … */
export const listKey = (view, filter = "all") => `${view.type}:${view.id ?? ""}:${filter}`;

/** The last 30 days of a list, but never fewer than its newest 20 rows. */
export function trimRows(rows, now = Date.now()) {
  const since = now - LIST_DAYS * 86400000;
  const recent = rows.filter((r) => r.received_at && Date.parse(r.received_at) >= since);
  return recent.length >= LIST_MIN ? recent : rows.slice(0, Math.max(LIST_MIN, recent.length));
}

export const saveList = (key, rows) => soft(() => put("lists", { key, rows: trimRows(rows), saved_at: new Date().toISOString() }));
export const readList = (key) => soft(async () => (await get("lists", key)) ?? null);

/** Searching while offline: the kept rows of this view that carry every word. */
export function searchRows(rows, query) {
  const words = query.toLocaleLowerCase().split(/\s+/u).filter(Boolean);
  if (!words.length) return rows;
  return rows.filter((r) => {
    const text = [r.subject, r.from_name, r.from_email, r.to, r.preview].filter(Boolean).join(" ").toLocaleLowerCase();
    return words.every((w) => text.includes(w));
  });
}

// ---- messages ----------------------------------------------------------

export async function saveMessage(message) {
  await soft(async () => {
    await put("messages", { ...message, saved_at: new Date().toISOString() });
    const rows = await all("messages");
    if (rows.length <= MESSAGE_CAP) return;
    rows.sort((a, b) => (a.saved_at < b.saved_at ? -1 : 1));
    for (const r of rows.slice(0, rows.length - MESSAGE_CAP)) await del("messages", r.id);
  });
}
export const readMessage = (id) => soft(async () => (await get("messages", id)) ?? null);

// ---- attachments -------------------------------------------------------

/** Keeps a file, then drops the least recently used ones until all fit under the cap. */
export async function saveFile(meta, blob, cap = FILE_CAP) {
  if (blob.size > cap) return false;
  return soft(async () => {
    await put("files", { id: meta.id, filename: meta.filename, mime: meta.mime ?? blob.type, size: blob.size, blob, used_at: new Date().toISOString() });
    const rows = (await all("files")).sort((a, b) => (a.used_at < b.used_at ? -1 : 1));
    let total = rows.reduce((s, r) => s + r.size, 0);
    for (const r of rows) {
      if (total <= cap || r.id === meta.id) continue;
      await del("files", r.id);
      total -= r.size;
    }
    return true;
  }, false);
}
export async function readFile(id) {
  return soft(async () => {
    const row = await get("files", id);
    if (row) await put("files", { ...row, used_at: new Date().toISOString() });
    return row ?? null;
  });
}
export const dropFile = (id) => soft(() => del("files", id));
/** Which of these attachments are kept here, and how much all kept files take. */
export async function keptFiles() {
  return soft(
    async () => {
      const rows = await all("files");
      return { ids: new Set(rows.map((r) => r.id)), bytes: rows.reduce((s, r) => s + r.size, 0) };
    },
    { ids: new Set(), bytes: 0 },
  );
}

// ---- mails written offline ----------------------------------------------

/**
 * kind "draft": the composer's text, kept until the server has it;
 * kind "send": waiting to be sent. `server_id` is the draft row the server
 * gave it on the first try, so a retry sends that row and never a second mail.
 */
export async function keepPending(key, kind, payload, extra = {}) {
  await soft(async () => {
    const old = await get("pending", key);
    await put("pending", { ...old, ...extra, key, kind, payload, created_at: old?.created_at ?? new Date().toISOString(), updated_at: new Date().toISOString(), error: null });
  });
}
export const dropPending = (key) => soft(() => del("pending", key));
export const readPending = (key) => soft(async () => (await get("pending", key)) ?? null);
export async function listPending() {
  return soft(async () => (await all("pending")).sort((a, b) => (a.created_at < b.created_at ? -1 : 1)), []);
}
const patchPending = (key, patch) =>
  soft(async () => {
    const row = await get("pending", key);
    if (row) await put("pending", { ...row, ...patch });
  });

// Composers open in this tab: their drafts are saved by the composer itself, never by the flush.
const live = new Set();
export const holdPending = (key) => live.add(key);
export const releasePending = (key) => live.delete(key);

let flushing = null;

/**
 * Sends what waited, oldest first: a draft is saved, a mail is saved as a
 * draft (once — its id is kept) and then sent. A mail the server says is no
 * longer a draft was sent by an earlier try whose answer was lost: it is done.
 * Stops at the first call that does not reach the server, to try again later.
 *
 * @param {{ save: (p: object) => Promise<object>, send: (p: object) => Promise<object> }} calls
 * @returns {Promise<{ sent: number, saved: number, failed: number, left: number }>}
 */
export function flushPending({ save, send }) {
  flushing ??= (async () => {
    const out = { sent: 0, saved: 0, failed: 0, left: 0 };
    try {
      for (const item of await listPending()) {
        if (live.has(item.key) || item.error) {
          out.left += 1;
          continue;
        }
        let id = item.payload.id ?? item.server_id ?? null;
        const saved = await save({ ...item.payload, id: id ?? undefined });
        if (saved.status !== "ok") {
          if (isSentAlready(saved)) {
            await dropPending(item.key);
            out.sent += item.kind === "send" ? 1 : 0;
            continue;
          }
          await patchPending(item.key, { error: firstError(saved) });
          out.failed += 1;
          continue;
        }
        id = saved.data.id;
        if (item.kind === "draft") {
          await dropPending(item.key);
          out.saved += 1;
          continue;
        }
        await patchPending(item.key, { server_id: id });
        const res = await send({ ...item.payload, id });
        if (res.status === "ok" || isSentAlready(res)) {
          await dropPending(item.key);
          out.sent += 1;
        } else {
          await patchPending(item.key, { error: firstError(res) });
          out.failed += 1;
        }
      }
    } catch {
      // The server did not answer: what is left waits for the next try.
      out.left = (await listPending()).length;
    } finally {
      flushing = null;
    }
    return out;
  })();
  return flushing;
}

const firstError = (res) => Object.values(res.errors ?? {})[0]?.[0] ?? res.message ?? "error";
const isSentAlready = (res) => Boolean(res.errors?.id);

/** Lets a mail that failed on the server be tried again (after it was opened and fixed, or as it is). */
export const retryPending = (key) => patchPending(key, { error: null });

// ---- connection --------------------------------------------------------

function subscribe(callback) {
  window.addEventListener("online", callback);
  window.addEventListener("offline", callback);
  return () => {
    window.removeEventListener("online", callback);
    window.removeEventListener("offline", callback);
  };
}

/** The browser's own idea of being online; the server's answers add "unreachable" on top. */
export function useOnline() {
  return useSyncExternalStore(
    subscribe,
    () => navigator.onLine,
    () => true,
  );
}

/** A server action that never reached the server (the network, not an answer): treated as offline. */
export function unreachable(error) {
  return typeof navigator !== "undefined" && (!navigator.onLine || error instanceof TypeError);
}

/** Asks the server quietly; a call that cannot reach it answers { status: "offline" } instead of throwing. */
export async function reach(fn) {
  if (typeof navigator !== "undefined" && !navigator.onLine) return { status: "offline" };
  try {
    return await quiet(fn);
  } catch (error) {
    if (unreachable(error)) return { status: "offline" };
    throw error;
  }
}
