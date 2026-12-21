"use client";

import { useEffect, useState } from "react";
import { mailMessages, mailBodies } from "./mail-read";
import {
  reach,
  keepSince,
  keptMessageIds,
  keptFiles,
  pruneOld,
  readMeta,
  saveIndex,
  saveMessage,
  saveFile,
  PREFETCH_FILE_MAX,
} from "@/lib/mail-offline";

const BATCH = 20;
const AGAIN_MINUTES = 15;
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * Mail (AnnotechERP 40; the user, 2026-12-21: "১২ মাস, ফোল্ডার বেছে নেওয়া
 * ঐচ্ছিক"): brings the last 12 months of the person's mail onto this PC, as
 * Outlook fills its .pst — every folder's list, each mail's text, and the
 * attachments up to 25 MB (larger ones when clicked). It runs while the mail
 * screen is open and online, one batch at a time, then again every 15
 * minutes for what is new; what is kept already is not asked for again. The
 * ERP server keeps none of it (LIST): each batch passes through from the
 * mail server.
 *
 * @returns {{ done: number, total: number, running: boolean, finished: boolean } | null}
 */
function usePcCopy({ ws, online, enabled }) {
  const [progress, setProgress] = useState(null);
  const account = ws.mailboxes[0];

  useEffect(() => {
    if (!enabled || !online || !account) return undefined;
    let stop = false;

    const run = async () => {
      await pruneOld();
      const since = keepSince();
      const have = await keptMessageIds();
      const files = (await keptFiles()).ids;
      // The Inbox first, then Sent, then the rest.
      const order = { inbox: 0, sent: 1 };
      const folders = account.folders
        .filter((f) => f.selectable)
        .sort((a, b) => (order[a.kind] ?? 9) - (order[b.kind] ?? 9));
      const missing = [];
      for (const f of folders) {
        const rows = [];
        let cursor = null;
        do {
          const res = await reach(() =>
            mailMessages({
              folder: f.id,
              per: 500,
              cursor: cursor ?? undefined,
            }),
          );
          if (stop || res.status !== "ok") return;
          const page = res.data.rows;
          rows.push(
            ...page.filter((r) => Date.parse(r.received_at ?? "") >= since),
          );
          cursor = res.data.cursor;
          if (page.length && Date.parse(page.at(-1).received_at ?? "") < since)
            break;
        } while (cursor);
        await saveIndex(f.id, rows);
        for (const r of rows) if (!have.has(r.id)) missing.push(r.id);
      }
      if (stop) return;
      setProgress({
        done: 0,
        total: missing.length,
        running: missing.length > 0,
        finished: missing.length === 0,
      });

      let done = 0;
      for (let i = 0; i < missing.length && !stop; i += BATCH) {
        if (!navigator.onLine) return;
        const res = await reach(() => mailBodies(missing.slice(i, i + BATCH)));
        if (stop || res.status === "offline") return;
        if (res.status === "ok") {
          for (const m of res.data) {
            await saveMessage(m);
            for (const a of m.attachments ?? []) {
              if (
                stop ||
                files.has(a.id) ||
                !a.size ||
                a.size > PREFETCH_FILE_MAX
              )
                continue;
              try {
                const file = await fetch(`/api/mail/attachments/${a.id}`);
                if (
                  file.ok &&
                  (await saveFile(
                    { ...a, received_at: m.received_at },
                    await file.blob(),
                  ))
                )
                  files.add(a.id);
              } catch {
                // Not now; the next round tries again.
              }
            }
          }
        }
        done = Math.min(missing.length, i + BATCH);
        setProgress({
          done,
          total: missing.length,
          running: true,
          finished: false,
        });
        await sleep(250); // gentle on the mail server, which serves everyone's PCs
      }
      if (!stop)
        setProgress({
          done: missing.length,
          total: missing.length,
          running: false,
          finished: true,
        });
    };

    const start = () =>
      queueMicrotask(() =>
        run().catch(() =>
          setProgress((p) => (p ? { ...p, running: false } : p)),
        ),
      );
    start();
    const again = setInterval(start, AGAIN_MINUTES * 60000);
    return () => {
      stop = true;
      clearInterval(again);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- one round per account, setting or connection change
  }, [enabled, online, account?.id]);

  return progress;
}

/** Whether this PC keeps the mail (on unless the person switched it off here). */
async function pcCopyOn() {
  return (await readMeta("pc:on")) !== false;
}

export { usePcCopy, pcCopyOn };
