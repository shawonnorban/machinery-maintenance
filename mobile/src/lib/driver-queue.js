/**
 * What a driver does with no network (Transport step 4, part 2; plan §11):
 * starting or ending a trip or the day, a road expense, a fuel fill, a
 * breakdown — kept on the phone, photos and all, and sent in order when the
 * server answers again. The time is when it was done on the phone, not when
 * it reached the server. Each carries its own id (`client_ref`) and the
 * server takes a repeat once, so an answer lost on the way makes nothing
 * twice. A refusal stays on the entry, with the reason, until the driver
 * deletes it.
 */
import { useEffect, useState } from "react";
import Storage from "expo-sqlite/kv-store";
import * as Crypto from "expo-crypto";
import { File, Paths } from "expo-file-system";
import { serverNow } from "./clock";

const KEY = "driver_queue";
const listeners = new Set();
let queue = read();
let sending = false;

function read() {
  try {
    return JSON.parse(Storage.getItemSync(KEY) ?? "[]");
  } catch {
    return [];
  }
}

function save(next) {
  queue = next;
  Storage.setItemSync(KEY, JSON.stringify(next));
  listeners.forEach((listener) => listener(next));
}

/** Now on the factory's clock as the forms send it: "2026-12-05T08:30". */
export const dhakaNow = () => new Date(serverNow().getTime() + 6 * 3600000).toISOString().slice(0, 16);

/** A photo moved out of the camera's cache, which the phone may empty, into the app's own folder. */
function keepPhoto(uri) {
  try {
    const from = new File(uri);
    const to = new File(Paths.document, `drv-${Crypto.randomUUID()}.jpg`);
    from.copy(to);
    return to.uri;
  } catch {
    return uri;
  }
}

function forget(uri) {
  try {
    const f = new File(uri);
    if (f.exists) f.delete();
  } catch {
    // Already gone.
  }
}

/**
 * Kept, then sent: `path` and `body` as they would go now, `photos` the
 * fields that wait on a photo ({ photo_id: uri }), `label` what the list shows.
 */
export function keepAction(path, body, photos = {}, label = "") {
  const key = Crypto.randomUUID();
  const kept = Object.fromEntries(Object.entries(photos).filter(([, uri]) => uri).map(([field, uri]) => [field, keepPhoto(uri)]));
  save([...queue, { key, path, body: { ...body, client_ref: key }, photos: kept, ids: {}, label, at: dhakaNow(), error: null }]);

  return key;
}

export function dropAction(key) {
  const row = queue.find((r) => r.key === key);
  Object.values(row?.photos ?? {}).forEach(forget);
  save(queue.filter((r) => r.key !== key));
}

export function retryAction(key) {
  save(queue.map((r) => (r.key === key ? { ...r, error: null } : r)));
}

/**
 * Each entry, oldest first, through `call` (the session's): its photos up
 * first (once — the stored id is kept), then the action. No answer stops the
 * round; a refusal is kept on the entry and the next goes on.
 */
export async function sendActions(call) {
  if (sending || queue.length === 0) return 0;
  sending = true;
  let sent = 0;
  try {
    for (const item of [...queue]) {
      if (item.error) continue;
      try {
        const ids = { ...item.ids };
        for (const [field, uri] of Object.entries(item.photos)) {
          if (ids[field]) continue;
          const form = new FormData();
          form.append("file", new File(uri));
          const photo = await call("/transport/mobile/photos", { method: "POST", body: form, deadline: 60000 });
          ids[field] = photo.id;
          save(queue.map((r) => (r.key === item.key ? { ...r, ids } : r)));
        }
        await call(item.path, { method: "POST", body: { ...item.body, ...ids }, deadline: 30000 });
        dropAction(item.key);
        sent += 1;
      } catch (error) {
        if (error.status === 0 || error.status === 401 || error.status >= 500) break;
        save(queue.map((r) => (r.key === item.key ? { ...r, error: error.message } : r)));
      }
    }
  } finally {
    sending = false;
  }

  return sent;
}

/** What waits on the phone, kept up to date. */
export function useActions() {
  const [list, setList] = useState(queue);

  useEffect(() => {
    listeners.add(setList);

    return () => listeners.delete(setList);
  }, []);

  return list;
}

/** Whether something for this path waits (a trip started on the phone shows as started). */
export const waiting = (list, path) => list.some((r) => r.path === path && !r.error);
