"use client";

import { useCallback, useEffect, useMemo, useState, useTransition } from "react";
import {
  Archive, Ban, BookUser, CheckCheck, ChevronDown, ChevronRight, Clock, CloudOff, FileText, Flag, Folder, FolderInput, Forward, Inbox, Link2, ListTree, Mail, MailOpen, PenLine,
  PanelBottom, PanelRight, Paperclip, RefreshCw, Reply, ReplyAll, Search, Send, ShieldAlert, Sparkles, Square, Trash2,
} from "lucide-react";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/select";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { getEcho } from "@/lib/echo";
import { dateTime12 } from "@/lib/clock";
import { quiet } from "@/lib/busy";
import {
  mailWorkspace, mailMessages, mailMessage, mailFlags, mailMove, mailRefresh, mailComposeStart, mailOutgoingList, mailOutgoingShow, mailSaveDraft, mailSend,
  mailUnlink, mailAiImport,
} from "@/app/(app)/mail/actions";
import {
  reach, useOnline, claimMailOffline, saveWorkspace, listKey, saveList, readList, searchRows, saveMessage, readMessage, saveFile, readFile, dropFile, keptFiles,
  listPending, flushPending, saveMeta, readMeta, AUTO_FILE,
} from "@/lib/mail-offline";
import { MailCompose } from "./mail-compose";
import { MailAddressBook, MailSignatures } from "./mail-book";
import { MailReader } from "./mail-reader";
import { MailLinkDialog, MailLinkChips } from "./mail-links";
import { MailLevels, LEVEL_COLORS } from "./mail-levels";

const KIND_ICONS = { inbox: Inbox, sent: Send, drafts: FileText, trash: Trash2, junk: ShieldAlert, archive: Archive, other: Folder };
const PANE_KEY = "annotech.mail.pane";

/** Ctrl+E and the ribbon's Search Mail: to the list's search box. */
const focusSearch = () => document.getElementById("mail-search")?.focus();

// Dates are read on Dhaka's clock both on the server and in the browser, so the first paint matches (no hydration mismatch).
const TZ = "Asia/Dhaka";
const dayKey = new Intl.DateTimeFormat("en-CA", { timeZone: TZ, year: "numeric", month: "2-digit", day: "2-digit" });
/** Days since 1970 on Dhaka's calendar. */
function dayNo(date) {
  const [y, m, d] = dayKey.format(date).split("-").map(Number);
  return Date.UTC(y, m - 1, d) / 86400000;
}
const esc = (text) => String(text ?? "").replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" })[c]);
const people = (list) => (list ?? []).map((a) => (a.name ? `${a.name} <${a.email}>` : a.email)).join("; ");

/**
 * A reply or forward started without the server (step 5, offline): what the
 * server's own start would give, from the mail kept in this browser — the
 * thread headers are added by the server when it is saved.
 */
function localStart(mode, message, ws, sendable, signature, t) {
  const out = {
    mode, source_message_id: null, to: [], cc: [], bcc: [], subject: "", quote_html: "", forward_attachments: [], in_reply_to: null, references: null,
    accounts: sendable, mail_account_id: sendable[0]?.id, signature_html: signature ?? "",
  };
  if (mode === "NEW" || !message) return out;
  const own = new Set(ws.mailboxes.map((m) => m.email.toLowerCase()));
  const strip = (list) => (list ?? []).filter((a) => !own.has(String(a.email).toLowerCase()));
  const unique = (list) => list.filter((a, i) => list.findIndex((b) => b.email.toLowerCase() === a.email.toLowerCase()) === i);
  const sender = message.reply_to?.length ? message.reply_to : [{ name: message.from_name, email: message.from_email }];
  if (mode === "REPLY") out.to = sender;
  if (mode === "REPLY_ALL") {
    out.to = unique([...sender, ...strip(message.to)]);
    out.cc = strip(message.cc);
  }
  if (mode === "FORWARD") out.forward_attachments = (message.attachments ?? []).map((a) => ({ id: a.id, filename: a.filename, size: a.size }));
  const prefix = mode === "FORWARD" ? "FW: " : "RE: ";
  out.subject = prefix + String(message.subject ?? "").replace(/^(re|fw|fwd)\s*:\s*/i, "");
  out.source_message_id = message.id;
  if (sendable.some((a) => a.id === message.mail_account_id)) out.mail_account_id = message.mail_account_id;
  out.quote_html =
    '<hr style="border:none;border-top:1px solid #cbd5e1;margin:16px 0 8px"><div style="font-size:13px;color:#334155">' +
    `<b>${esc(t("app.from"))}:</b> ${esc(message.from_name ? `${message.from_name} <${message.from_email}>` : message.from_email)}<br>` +
    `<b>${esc(t("app.sent"))}:</b> ${esc(dateTime12(message.sent_at || message.received_at))}<br>` +
    `<b>${esc(t("app.to"))}:</b> ${esc(people(message.to))}${message.cc?.length ? `<br><b>Cc:</b> ${esc(people(message.cc))}` : ""}` +
    `<br><b>Subject:</b> ${esc(message.subject)}</div><br>${String(message.html ?? "").replace(/<style\b[^>]*>[\s\S]*?<\/style>/gi, "")}`;
  return out;
}

const timeLocale = (locale) => (locale.startsWith("bn") ? locale : "en-US"); // "10:42 AM", the product's 12-hour clock

/** Outlook's date groups: Today, Yesterday, this week's day names, Last Week, Two Weeks Ago, then month and year. */
function dateGroup(iso, t, locale) {
  if (!iso) return t("app.groups_date.older");
  const d = new Date(iso);
  const today = dayNo(new Date());
  const day = dayNo(d);
  if (day >= today) return t("app.groups_date.today");
  if (day === today - 1) return t("app.groups_date.yesterday");
  const monday = today - ((new Date(today * 86400000).getUTCDay() + 6) % 7);
  if (day >= monday) return new Intl.DateTimeFormat(locale, { weekday: "long", timeZone: TZ }).format(d);
  if (day >= monday - 7) return t("app.groups_date.last_week");
  if (day >= monday - 14) return t("app.groups_date.two_weeks");
  return new Intl.DateTimeFormat(locale, { month: "long", year: "numeric", timeZone: TZ }).format(d);
}

/** Today "10:42 AM", this week "Thu 6:07 PM", before "Sat 11/28" — always the 12-hour clock, on Dhaka's time. */
function listTime(iso, locale) {
  if (!iso) return "";
  const d = new Date(iso);
  const days = dayNo(new Date()) - dayNo(d);
  const tl = timeLocale(locale);
  if (days <= 0) return new Intl.DateTimeFormat(tl, { hour: "numeric", minute: "2-digit", hour12: true, timeZone: TZ }).format(d);
  if (days < 6) return new Intl.DateTimeFormat(tl, { weekday: "short", hour: "numeric", minute: "2-digit", hour12: true, timeZone: TZ }).format(d);
  return new Intl.DateTimeFormat(tl, { weekday: "short", month: "numeric", day: "numeric", timeZone: TZ }).format(d);
}

/**
 * Mail (AnnotechERP 40, step 3): the mail screen, Outlook style (user,
 * 2026-12-05 — "exactly like Outlook"). Ribbon (Home, Send / Receive, Folder,
 * View); the folder tree — Inbox with the person's levels, then each mailbox
 * and its folders; the date-grouped list with search and filters; the reading
 * pane right, bottom or off; the status bar. Reading opens a mail and marks
 * it read; Delete, Junk, Move, Unread/Read and Follow Up act at once here
 * and reach the server on the mail queue. New mail arrives by the person's
 * own channel (one event per sync) and a minute's poll besides. All of it
 * runs quietly — the list and the pane show their own loading, so the
 * app's "Please Wait" never covers the screen for a click on a mail.
 *
 * @param {{ initial: object, initialList: object, locale: string }} props
 */
function MailApp({ initial, initialList, locale }) {
  const t = useT("mail");
  const toast = useToastManager();
  const [busy, startTransition] = useTransition();
  const [ws, setWs] = useState(initial);
  const [view, setView] = useState({ type: "inbox", id: null });
  const [filter, setFilter] = useState("all");
  const [query, setQuery] = useState("");
  const [typed, setTyped] = useState("");
  const [rows, setRows] = useState(initialList.rows);
  const [cursor, setCursor] = useState(initialList.cursor);
  const [listLoading, setListLoading] = useState(false);
  const [selected, setSelected] = useState(() => new Set());
  const [openId, setOpenId] = useState(null);
  const [message, setMessage] = useState(null);
  const [messageLoading, setMessageLoading] = useState(false);
  const [tab, setTab] = useState("home");
  const [pane, setPane] = useState("right");
  const [collapsed, setCollapsed] = useState(() => new Set(initial.mailboxes.slice(1).map((m) => m.id)));
  const [levelsOpen, setLevelsOpen] = useState(false);
  const [moveOpen, setMoveOpen] = useState(false);
  const [moveTarget, setMoveTarget] = useState("");
  const [compose, setCompose] = useState(null); // { start, popped, key }
  const [outRows, setOutRows] = useState([]);
  const [bookOpen, setBookOpen] = useState(false);
  const [sigOpen, setSigOpen] = useState(false);
  const [linkOpen, setLinkOpen] = useState(false);
  const isOutgoing = view.type === "drafts" || view.type === "outbox";
  // Step 5: offline. The browser's own idea, or a call that did not reach the server.
  const online = useOnline();
  const [lost, setLost] = useState(false);
  const offline = !online || lost;
  const [cachedAt, setCachedAt] = useState(null); // the list shown was kept in this browser at … ("none": nothing kept)
  const [pending, setPending] = useState([]); // mails written offline: drafts here, and the Outbox waiting to send
  const [kept, setKept] = useState(() => new Set()); // attachments kept in this browser
  const [signatures, setSignatures] = useState({});

  useEffect(() => {
    claimMailOffline(initial.me);
    saveWorkspace(initial);
    keptFiles().then((k) => setKept(k.ids));
    listPending().then(setPending);
    Promise.all([readMeta("sig:new"), readMeta("sig:reply")]).then(([n, r]) => setSignatures({ new: n, reply: r }));
    // eslint-disable-next-line react-hooks/exhaustive-deps -- once, for whoever opened the page
  }, []);

  useEffect(() => {
    const saved = window.localStorage.getItem(PANE_KEY);
    if (saved === "right" || saved === "bottom" || saved === "off") queueMicrotask(() => setPane(saved));
  }, []);
  const choosePane = (p) => {
    setPane(p);
    window.localStorage.setItem(PANE_KEY, p);
  };

  const folders = useMemo(() => Object.fromEntries(ws.mailboxes.flatMap((m) => m.folders.map((f) => [f.id, { ...f, mailbox: m }]))), [ws]);
  const viewName =
    view.type === "folder"
      ? folders[view.id]?.name
      : view.type === "level"
        ? ws.levels.find((l) => l.id === view.id)?.name
        : view.type === "link"
          ? t("links.mails_view", { name: view.name })
          : t("app.all_inboxes");
  const viewKind = view.type === "folder" ? folders[view.id]?.kind : "inbox";
  const showMailbox = view.type !== "folder" && ws.mailboxes.length > 1;

  // Step 6: the records a mail is joined to, and AI Import.
  const setLinks = (links) => {
    setMessage((prev) => {
      if (!prev) return prev;
      const next = { ...prev, links };
      saveMessage(next);
      return next;
    });
  };
  async function aiImport() {
    if (!message || needNet()) return;
    const res = await quiet(() => mailAiImport(message.id));
    if (res.status !== "ok") {
      toast.add({ title: Object.values(res.errors ?? {})[0]?.[0] ?? res.message, type: "danger" });
      return;
    }
    setLinks(res.data.links);
    toast.add({ title: res.data.created ? t("links.ai_sent") : t("links.ai_already"), type: res.data.created ? "success" : "info" });
  }
  async function unlink(l) {
    if (!message || needNet()) return;
    const res = await quiet(() => mailUnlink(message.id, l.id));
    if (res.status === "ok") {
      setLinks(res.data.links);
      toast.add({ title: t("links.removed"), type: "success" });
    }
  }

  /** Sends what was written offline, once the server answers again. */
  const flush = useCallback(async () => {
    const waiting = await listPending();
    setPending(waiting);
    if (!waiting.some((p) => !p.error)) return;
    const out = await flushPending({ save: (p) => quiet(() => mailSaveDraft(p)), send: (p) => quiet(() => mailSend(p)) });
    setPending(await listPending());
    if (out.sent) toast.add({ title: t("offline.flushed", { n: out.sent }), type: "success" });
    if (out.failed) toast.add({ title: t("offline.flush_failed", { n: out.failed }), type: "danger" });
  }, [toast, t]);

  const refreshWorkspace = useCallback(async () => {
    const res = await reach(() => mailWorkspace());
    setLost(res.status === "offline");
    if (res.status === "ok") {
      setWs(res.data);
      saveWorkspace(res.data);
      flush();
    }
  }, [flush]);

  // Back online: the counts, the list, and the mails that waited (and, on opening, whatever waited from before).
  useEffect(() => {
    const back = () => refreshWorkspace();
    window.addEventListener("online", back);
    queueMicrotask(flush);
    return () => window.removeEventListener("online", back);
  }, [refreshWorkspace, flush]);

  /** Anything that changes mail on the server needs the server. */
  const needNet = () => {
    if (!offline) return false;
    toast.add({ title: t("offline.need"), type: "warning" });
    return true;
  };

  // The list is asked for through state; the effect below fetches it, and a newer ask drops an older answer (its cleanup).
  const [listAsk, setListAsk] = useState({ n: 0 });
  const loadList = useCallback(
    ({ more = false, nextView = view, nextFilter = filter, nextQuery = query } = {}) =>
      setListAsk((prev) => ({ n: prev.n + 1, view: nextView, filter: nextFilter, query: nextQuery, cursor: more ? cursor : null, more })),
    [view, filter, query, cursor],
  );
  useEffect(() => {
    if (listAsk.n === 0) return undefined; // the first page came with the page
    let gone = false;
    queueMicrotask(() => !gone && setListLoading(true));
    reach(() =>
      mailMessages({
        folder: listAsk.view.type === "folder" ? listAsk.view.id : undefined,
        level: listAsk.view.type === "level" ? listAsk.view.id : undefined,
        link: listAsk.view.type === "link" ? listAsk.view.id : undefined,
        filter: listAsk.filter === "all" ? undefined : listAsk.filter,
        q: listAsk.query || undefined,
        cursor: listAsk.cursor ?? undefined,
      }),
    ).then(async (res) => {
      if (gone) return;
      if (res.status === "offline") {
        // What this browser kept of the list (searched here when there are words).
        setLost(true);
        const keptList = await readList(listKey(listAsk.view, listAsk.filter));
        if (gone) return;
        setListLoading(false);
        if (!listAsk.more) setRows(searchRows(keptList?.rows ?? [], listAsk.query ?? ""));
        setCursor(null);
        setCachedAt(keptList?.saved_at ?? "none");
        return;
      }
      setLost(false);
      setListLoading(false);
      if (res.status !== "ok") {
        toast.add({ title: res.message, type: "danger" });
        return;
      }
      setCachedAt(null);
      setRows((prev) => (listAsk.more ? [...prev, ...res.data.rows] : res.data.rows));
      setCursor(res.data.cursor);
    });
    return () => {
      gone = true;
    };
  }, [listAsk, toast]);

  // Whatever the server's list shows (its own rows, kept in the browser as they change), this view's next visit offline starts from it.
  useEffect(() => {
    if (cachedAt || query || isOutgoing || listLoading || rows.length === 0) return;
    saveList(listKey(view, filter), rows);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- kept whenever the rows change
  }, [rows]);

  const loadOutgoing = useCallback(async (box) => {
    listPending().then(setPending);
    const res = await reach(() => mailOutgoingList(box));
    if (res.status === "ok") setOutRows(res.data);
  }, []);

  function go(nextView) {
    setView(nextView);
    setSelected(new Set());
    setOpenId(null);
    setMessage(null);
    // Another folder's rows must not stay on screen while this one loads.
    setRows([]);
    setCursor(null);
    setOutRows([]);
    if (nextView.type === "drafts" || nextView.type === "outbox") {
      loadOutgoing(nextView.type);
      return;
    }
    loadList({ nextView });
  }

  // Writing: New / Reply / Reply All / Forward start from what the server prepares; a draft opens as it was saved.
  const sendable = ws.mailboxes.filter((m) => m.can_send).map((m) => ({ id: m.id, email: m.email, display_name: m.display_name }));
  async function startCompose(mode) {
    const from = view.type === "folder" ? folders[view.id]?.mailbox?.id : undefined;
    const res = await reach(() => mailComposeStart(mode, mode === "NEW" ? undefined : message?.id, from));
    if (res.status === "offline") {
      setLost(true);
      const start = localStart(mode, message, ws, sendable, mode === "NEW" ? signatures.new : signatures.reply, t);
      if (mode === "NEW" && sendable.some((a) => a.id === from)) start.mail_account_id = from;
      setCompose((prev) => ({ start, popped: pane === "off", key: (prev?.key ?? 0) + 1 }));
      return;
    }
    if (res.status === "ok") {
      // The signature a new mail / a reply starts with, for writing offline next time.
      const which = mode === "NEW" ? "new" : "reply";
      saveMeta(`sig:${which}`, res.data.signature_html ?? "");
      setSignatures((prev) => ({ ...prev, [which]: res.data.signature_html ?? "" }));
    }
    if (res.status !== "ok") {
      toast.add({ title: res.message, type: "danger" });
      return;
    }
    setCompose((prev) => ({ start: res.data, popped: pane === "off", key: (prev?.key ?? 0) + 1 }));
  }
  async function openOutgoing(row) {
    if (row.local) {
      // Written offline: opens as it was kept; saved again, it is a draft here (or on the server, once online).
      const start = { ...row.item.start, local_key: row.item.key, id: row.item.server_id ?? row.item.start?.id ?? null, accounts: sendable };
      setCompose((prev) => ({ start, popped: pane === "off", key: (prev?.key ?? 0) + 1 }));
      return;
    }
    if (!["DRAFT", "FAILED"].includes(row.status)) return;
    if (needNet()) return;
    const res = await quiet(() => mailOutgoingShow(row.id));
    if (res.status !== "ok") {
      toast.add({ title: res.message, type: "danger" });
      return;
    }
    setCompose((prev) => ({ start: res.data, popped: pane === "off", key: (prev?.key ?? 0) + 1 }));
  }
  function composeDone() {
    setCompose(null);
    refreshWorkspace();
    listPending().then(setPending);
    if (isOutgoing) loadOutgoing(view.type);
  }

  const open = useCallback(
    async (id, { images = false } = {}) => {
      setOpenId(id);
      setSelected(new Set([id]));
      setMessageLoading(true);
      const res = await reach(() => mailMessage(id, { images }));
      if (res.status === "offline") {
        // A mail opened here before is kept whole; others wait for the connection.
        setLost(true);
        const keptMessage = await readMessage(id);
        setMessageLoading(false);
        setMessage(keptMessage);
        if (!keptMessage) toast.add({ title: t("offline.not_kept"), type: "warning" });
        return;
      }
      setLost(false);
      setMessageLoading(false);
      if (res.status !== "ok") {
        toast.add({ title: res.message, type: "danger" });
        return;
      }
      setMessage(res.data);
      saveMessage(res.data);
      setRows((prev) => prev.map((r) => (r.id === id ? { ...r, is_read: true } : r)));
      refreshWorkspace();
    },
    [toast, refreshWorkspace, t],
  );

  // Attachments: opened here (up to 10 MB) or kept on purpose, they open offline too (500 MB a browser, oldest out first).
  async function keepFile(a, silent = false) {
    try {
      const res = await fetch(`/api/mail/attachments/${a.id}`);
      if (!res.ok) throw new Error(String(res.status));
      const ok = await saveFile(a, await res.blob());
      setKept((await keptFiles()).ids);
      if (!silent) toast.add({ title: ok ? t("offline.file_kept", { name: a.filename }) : t("offline.file_too_big", { name: a.filename }), type: ok ? "success" : "warning" });
    } catch {
      if (!silent) toast.add({ title: t("offline.file_failed", { name: a.filename }), type: "danger" });
    }
  }
  async function forgetFile(a) {
    await dropFile(a.id);
    setKept((await keptFiles()).ids);
  }
  async function openFile(a, e) {
    if (!offline) {
      if (!kept.has(a.id) && a.size && a.size <= AUTO_FILE) keepFile(a, true);
      return; // the link opens as usual
    }
    e.preventDefault();
    const row = await readFile(a.id);
    if (!row) {
      toast.add({ title: t("offline.file_not_kept", { name: a.filename }), type: "warning" });
      return;
    }
    const url = URL.createObjectURL(row.blob);
    const link = document.createElement("a");
    link.href = url;
    link.download = row.filename || "file";
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 60000);
  }

  // The person's own channel: new mail (a toast) or a change (a refresh); and a minute's poll besides.
  useEffect(() => {
    const echo = getEcho();
    const channel = echo && ws.me ? echo.private(`user.${ws.me}`) : null;
    channel?.listen(".mail.event", (payload) => {
      refreshWorkspace();
      loadList();
      if (payload.kind === "sent") toast.add({ title: t("compose.sent", { subject: payload.data?.subject || "—" }), type: "success" });
      if (payload.kind === "failed") toast.add({ title: t("compose.failed", { subject: payload.data?.subject || "—", error: payload.data?.error ?? "" }), type: "danger" });
      if (payload.kind === "new" && payload.data?.count) {
        toast.add({
          title: t("app.new_mail", { n: payload.data.count, email: payload.data.email }),
          description: [payload.data.from, payload.data.subject].filter(Boolean).join(" — "),
          type: "info",
        });
      }
    });
    const tick = setInterval(refreshWorkspace, 60000);
    return () => {
      clearInterval(tick);
      channel?.stopListening(".mail.event"); // the channel itself stays: the chat and the bell ride it
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- one subscription for the page's life
  }, [ws.me]);

  const ids = [...selected];
  const first = rows.find((r) => r.id === ids[0]) ?? null;

  function flags(change) {
    if (!ids.length || needNet()) return;
    setRows((prev) => prev.map((r) => (selected.has(r.id) ? { ...r, ...("read" in change ? { is_read: change.read } : {}), ...("flagged" in change ? { is_flagged: change.flagged } : {}) } : r)));
    if (message && selected.has(message.id)) setMessage({ ...message, ...("flagged" in change ? { is_flagged: change.flagged } : {}) });
    startTransition(async () => {
      const res = await quiet(() => mailFlags(ids, change));
      if (res.status !== "ok") toast.add({ title: res.message, type: "danger" });
      refreshWorkspace();
    });
  }

  function move(to, done) {
    if (!ids.length || needNet()) return;
    const gone = new Set(ids);
    setRows((prev) => prev.filter((r) => !gone.has(r.id)));
    if (message && gone.has(message.id)) setMessage(null);
    setSelected(new Set());
    startTransition(async () => {
      const res = await quiet(() => mailMove(ids, to));
      if (res.status !== "ok") {
        toast.add({ title: Object.values(res.errors ?? {})[0]?.[0] ?? res.message, type: "danger" });
        loadList();
        return;
      }
      toast.add({ title: done, type: "success" });
      refreshWorkspace();
    });
  }

  function refreshAll() {
    if (needNet()) return;
    startTransition(async () => {
      const res = await quiet(() => mailRefresh());
      if (res.status === "ok") toast.add({ title: t("app.queued"), type: "info" });
      setTimeout(() => {
        refreshWorkspace();
        loadList();
      }, 8000);
    });
  }

  function clickRow(e, row) {
    if (e.ctrlKey || e.metaKey) {
      const next = new Set(selected);
      next.has(row.id) ? next.delete(row.id) : next.add(row.id);
      setSelected(next);
      return;
    }
    if (pane === "off") {
      setSelected(new Set([row.id]));
      return;
    }
    open(row.id);
  }

  function onKeyDown(e) {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "e") {
      e.preventDefault();
      focusSearch();
    } else if (e.key === "Delete" && ids.length && e.target.tagName !== "INPUT") {
      move("trash", t("app.deleted"));
    }
  }

  // Counts for the status bar: the folder's own, or the Inboxes of the level / of all mailboxes.
  const inboxes = ws.mailboxes.flatMap((m) => m.folders.filter((f) => f.kind === "inbox").map((f) => ({ ...f, account: m.id })));
  const scopeFolders =
    view.type === "folder" ? [folders[view.id]].filter(Boolean) : view.type === "level" ? inboxes.filter((f) => ws.levels.find((l) => l.id === view.id)?.account_ids.includes(f.account)) : inboxes;
  const totals =
    view.type === "link"
      ? { items: rows.length, unread: rows.filter((r) => !r.is_read).length }
      : { items: scopeFolders.reduce((s, f) => s + (f.total ?? 0), 0), unread: scopeFolders.reduce((s, f) => s + (f.unread ?? 0), 0) };
  const syncing = ws.mailboxes.some((m) => m.sync_state === "QUEUED" || m.sync_state === "RUNNING");
  const failing = ws.mailboxes.some((m) => m.sync_state === "ERROR");
  const lastSync = ws.mailboxes.map((m) => m.last_sync_ok_at).filter(Boolean).sort().at(-1);

  // Reply / Forward: a mail is open and its mailbox may send.
  const replyable = Boolean(openId && message?.can_send);
  const soonSend = t("send.not_allowed");
  const inJunk = viewKind === "junk";
  const ribbon = {
    home: [
      {
        label: t("app.groups.new"),
        large: [{ icon: Mail, label: t("app.b.new_email"), onClick: () => startCompose("NEW"), disabled: !ws.can_send, title: ws.can_send ? undefined : t("send.none"), tone: "text-brand" }],
        small: [{ icon: PenLine, label: t("sig.title"), onClick: () => setSigOpen(true), net: true }],
      },
      {
        label: t("app.groups.delete"),
        large: [{ icon: Trash2, label: t("app.b.delete"), onClick: () => move("trash", t("app.deleted")), disabled: !ids.length, net: true }],
        small: [inJunk ? { icon: Inbox, label: t("app.b.not_junk"), onClick: () => move("inbox", t("app.moved")), disabled: !ids.length, net: true } : { icon: Ban, label: t("app.b.junk"), onClick: () => move("junk", t("app.moved")), disabled: !ids.length, tone: "text-danger", net: true }],
      },
      {
        label: t("app.groups.respond"),
        large: [
          { icon: Reply, label: t("app.b.reply"), onClick: () => startCompose("REPLY"), disabled: !replyable, title: replyable ? undefined : soonSend, tone: "text-brand" },
          { icon: ReplyAll, label: t("app.b.reply_all"), onClick: () => startCompose("REPLY_ALL"), disabled: !replyable, title: replyable ? undefined : soonSend, tone: "text-brand" },
          { icon: Forward, label: t("app.b.forward"), onClick: () => startCompose("FORWARD"), disabled: !replyable, title: replyable ? undefined : soonSend, tone: "text-brand" },
        ],
      },
      {
        label: t("app.groups.quick"),
        box: true,
        small: [
          { icon: Sparkles, label: t("app.b.ai_import"), onClick: aiImport, disabled: !openId || !message || !ws.can_ai_import, title: ws.can_ai_import ? undefined : t("links.ai_none"), tone: "text-violet-600", net: true },
          {
            icon: Link2,
            label: t("app.b.link_order"),
            onClick: () => setLinkOpen(true),
            disabled: !openId || !message || !ws.link_types?.length,
            title: ws.link_types?.length ? undefined : t("links.link_none"),
            tone: "text-success",
            net: true,
          },
          { icon: Archive, label: t("app.b.archive"), onClick: () => move("archive", t("app.moved")), disabled: !ids.length, net: true },
        ],
      },
      { label: t("app.groups.move"), large: [{ icon: FolderInput, label: t("app.b.move"), onClick: () => setMoveOpen(true), disabled: !ids.length, tone: "text-warning", net: true }] },
      {
        label: t("app.groups.tags"),
        large: [
          { icon: first?.is_read ? Mail : MailOpen, label: t("app.b.unread_read"), onClick: () => flags({ read: !first?.is_read }), disabled: !ids.length, tone: "text-warning", net: true },
          { icon: Flag, label: t("app.b.follow_up"), onClick: () => flags({ flagged: !first?.is_flagged }), disabled: !ids.length, tone: "text-danger", net: true },
        ],
      },
      {
        label: t("app.groups.find"),
        small: [
          { icon: Search, label: t("app.b.search"), onClick: () => focusSearch() },
          { icon: BookUser, label: t("book.title"), onClick: () => setBookOpen(true), net: true },
        ],
      },
      { label: t("app.groups.send"), large: [{ icon: RefreshCw, label: t("app.b.send_receive"), onClick: refreshAll, disabled: busy, tone: "text-success", net: true }] },
    ],
    send: [
      { label: t("app.groups.send"), large: [{ icon: RefreshCw, label: t("app.b.send_receive"), onClick: refreshAll, disabled: busy, tone: "text-success", net: true }] },
    ],
    folder: [
      { label: t("app.groups.levels"), large: [{ icon: ListTree, label: t("app.b.organize"), onClick: () => setLevelsOpen(true), tone: "text-brand", net: true }] },
      {
        label: t("app.groups.clean"),
        large: [
          {
            icon: CheckCheck,
            net: true,
            label: t("app.b.mark_all"),
            onClick: () => {
              const unread = rows.filter((r) => !r.is_read).map((r) => r.id);
              if (!unread.length || needNet()) return;
              setRows((prev) => prev.map((r) => ({ ...r, is_read: true })));
              startTransition(async () => {
                await quiet(() => mailFlags(unread, { read: true }));
                refreshWorkspace();
              });
            },
            tone: "text-success",
          },
        ],
      },
    ],
    view: [
      {
        label: t("app.groups.layout"),
        large: [
          { icon: PanelRight, label: t("app.b.pane_right"), onClick: () => choosePane("right"), active: pane === "right", tone: "text-brand" },
          { icon: PanelBottom, label: t("app.b.pane_bottom"), onClick: () => choosePane("bottom"), active: pane === "bottom", tone: "text-brand" },
          { icon: Square, label: t("app.b.pane_off"), onClick: () => choosePane("off"), active: pane === "off", tone: "text-brand" },
        ],
      },
    ],
  };

  // The list's date groups.
  const groups = rows.map((r) => dateGroup(r.received_at, t, locale));
  const listRows = rows.map((r, i) => ({ ...r, group: groups[i], head: i === 0 || groups[i] !== groups[i - 1] }));
  const outbound = viewKind === "sent" || viewKind === "drafts";

  const list = (
    <section aria-label={viewName} className={`flex min-h-0 min-w-0 flex-col border border-border bg-surface ${pane === "right" ? "w-[380px] shrink-0" : pane === "bottom" ? "h-[42%] shrink-0" : "flex-1"}`}>
      <div className="flex flex-col gap-1 border-b border-border p-1.5">
        <label className="flex h-7 items-center gap-1.5 border border-border bg-surface px-2 focus-within:border-brand">
          <input
            id="mail-search"
            type="search"
            value={typed}
            onChange={(e) => setTyped(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === "Enter") {
                setQuery(typed.trim());
                loadList({ nextQuery: typed.trim() });
              }
            }}
            placeholder={t("app.search_in", { name: viewName })}
            aria-label={t("app.search_in", { name: viewName })}
            className="min-w-0 flex-1 bg-transparent text-xs text-foreground outline-none"
          />
          <Search className="size-3.5 text-brand" aria-hidden />
        </label>
        <div className="flex items-center justify-between gap-2 text-xs text-foreground-muted">
          <span>
            {t("app.arrange")} · {t("app.newest")}
          </span>
          <select
            value={filter}
            onChange={(e) => {
              setFilter(e.target.value);
              loadList({ nextFilter: e.target.value });
            }}
            aria-label={t("app.filter.all")}
            className="h-6 rounded-sm border border-border bg-surface px-1 text-xs text-foreground"
          >
            {["all", "unread", "flagged", "attachments"].map((f) => (
              <option key={f} value={f}>
                {t(`app.filter.${f}`)}
              </option>
            ))}
          </select>
        </div>
      </div>
      {cachedAt ? (
        <p className="flex items-center gap-1.5 border-b border-warning/30 bg-warning-subtle px-2 py-1 text-[11px] text-foreground">
          <CloudOff className="size-3.5 shrink-0 text-warning" aria-hidden />
          {cachedAt === "none" ? t("offline.nothing_kept") : t("offline.kept_at", { time: dateTime12(cachedAt, { short: true }) })}
        </p>
      ) : null}
      <div className="min-h-0 flex-1 overflow-y-auto" role="listbox" aria-multiselectable="true" aria-label={viewName}>
        {rows.length === 0 && !listLoading ? <p className="p-6 text-center text-sm text-foreground-muted">{query ? t("app.no_results") : t("app.empty")}</p> : null}
        {rows.length === 0 && listLoading ? <p className="p-6 text-center text-sm text-foreground-muted">{t("app.loading")}</p> : null}
        {listRows.map((r) => {
          const on = selected.has(r.id);
          const unread = !r.is_read;
          return (
            <div key={r.id}>
              {r.head ? <div className="mx-2 mt-2 border-b border-border px-1 pb-0.5 text-xs font-bold text-foreground">{r.group}</div> : null}
              <div
                role="option"
                aria-selected={on}
                tabIndex={0}
                onClick={(e) => clickRow(e, r)}
                onKeyDown={(e) => e.key === "Enter" && open(r.id)}
                className={`flex cursor-default gap-2 border-b border-border/60 px-2 py-1.5 text-xs outline-none ${on ? "bg-brand-subtle ring-1 ring-brand/40 ring-inset" : "hover:bg-surface-muted"}`}
              >
                {unread ? <Mail className="mt-0.5 size-4 shrink-0 text-warning" aria-hidden /> : <MailOpen className="mt-0.5 size-4 shrink-0 text-foreground-muted" aria-hidden />}
                <div className="min-w-0 flex-1">
                  <div className={`flex gap-2 ${unread ? "font-bold text-foreground" : "text-foreground"}`}>
                    <span className="min-w-0 flex-1 truncate">{outbound ? r.to || "—" : r.from_name || r.from_email}</span>
                    <span className={`shrink-0 ${unread ? "text-brand" : "text-foreground-muted"}`}>{listTime(r.received_at, locale)}</span>
                  </div>
                  <div className={`flex items-center gap-1 ${unread ? "font-semibold text-foreground" : "text-foreground-muted"}`}>
                    <span className="min-w-0 flex-1 truncate">{r.subject || "—"}</span>
                    {r.has_attachments ? <Paperclip className="size-3 shrink-0 text-foreground-muted" aria-label="attachment" /> : null}
                  </div>
                  <div className="flex items-center gap-1 text-foreground-muted">
                    {showMailbox ? <span className="shrink-0 rounded-sm bg-surface-muted px-1 font-mono text-[10px]">{r.mailbox?.split("@")[0]}</span> : null}
                    <span className="min-w-0 flex-1 truncate">{r.preview}</span>
                  </div>
                </div>
                <button
                  type="button"
                  aria-label={t("app.b.follow_up")}
                  aria-pressed={r.is_flagged}
                  onClick={(e) => {
                    e.stopPropagation();
                    if (needNet()) return;
                    setSelected(new Set([r.id]));
                    setRows((prev) => prev.map((x) => (x.id === r.id ? { ...x, is_flagged: !x.is_flagged } : x)));
                    startTransition(async () => {
                      await quiet(() => mailFlags([r.id], { flagged: !r.is_flagged }));
                    });
                  }}
                  className="self-start p-0.5"
                >
                  <Flag className={`size-3.5 ${r.is_flagged ? "fill-danger text-danger" : "text-border-strong"}`} aria-hidden />
                </button>
              </div>
            </div>
          );
        })}
        {cursor ? (
          <button type="button" onClick={() => loadList({ more: true })} disabled={listLoading} className="w-full py-2 text-xs font-semibold text-brand hover:bg-surface-muted">
            {listLoading ? t("app.loading") : t("app.more")}
          </button>
        ) : null}
      </div>
    </section>
  );

  const localKind = view.type === "drafts" ? "draft" : "send";
  const localRows = pending
    .filter((p) => p.kind === localKind)
    .map((p) => ({ id: p.key, local: true, item: p, to: (p.payload.to ?? []).map((a) => a.name || a.email).join("; "), subject: p.payload.subject, updated_at: p.updated_at, error: p.error }));
  const localDrafts = pending.filter((p) => p.kind === "draft").length;
  const localSends = pending.filter((p) => p.kind === "send").length;

  const outgoingList = (
    <section aria-label={view.type === "drafts" ? t("compose.drafts") : t("compose.outbox")} className={`flex min-h-0 min-w-0 flex-col border border-border bg-surface ${pane === "right" ? "w-[380px] shrink-0" : pane === "bottom" ? "h-[42%] shrink-0" : "flex-1"}`}>
      <div className="border-b border-border px-2 py-1.5 text-xs font-semibold text-foreground">{view.type === "drafts" ? t("compose.drafts") : t("compose.outbox")}</div>
      <div className="min-h-0 flex-1 overflow-y-auto" role="listbox" aria-label={view.type}>
        {outRows.length === 0 && localRows.length === 0 ? <p className="p-6 text-center text-sm text-foreground-muted">{view.type === "drafts" ? t("compose.empty_drafts") : t("compose.empty_outbox")}</p> : null}
        {localRows.map((o) => (
          <div
            key={o.id}
            role="option"
            aria-selected={compose?.start?.local_key === o.id}
            tabIndex={0}
            onClick={() => openOutgoing(o)}
            onKeyDown={(e) => e.key === "Enter" && openOutgoing(o)}
            className={`flex cursor-default gap-2 border-b border-border/60 px-2 py-1.5 text-xs outline-none hover:bg-surface-muted ${compose?.start?.local_key === o.id ? "bg-brand-subtle" : ""}`}
          >
            <CloudOff className="mt-0.5 size-4 shrink-0 text-warning" aria-hidden />
            <div className="min-w-0 flex-1">
              <div className="flex gap-2 text-foreground">
                <span className="min-w-0 flex-1 truncate">{o.to || "—"}</span>
                <span className="shrink-0 text-foreground-muted">{listTime(o.updated_at, locale)}</span>
              </div>
              <div className="truncate text-foreground">{o.subject || "—"}</div>
              <div className={`truncate ${o.error ? "text-danger" : "text-warning"}`}>
                {o.error ? t("offline.refused", { error: o.error }) : view.type === "drafts" ? t("offline.draft_here") : t("offline.waiting")}
              </div>
            </div>
          </div>
        ))}
        {outRows.map((o) => (
          <div
            key={o.id}
            role="option"
            aria-selected={compose?.start?.id === o.id}
            tabIndex={0}
            onClick={() => openOutgoing(o)}
            onKeyDown={(e) => e.key === "Enter" && openOutgoing(o)}
            className={`flex cursor-default gap-2 border-b border-border/60 px-2 py-1.5 text-xs outline-none hover:bg-surface-muted ${compose?.start?.id === o.id ? "bg-brand-subtle" : ""}`}
          >
            <FileText className="mt-0.5 size-4 shrink-0 text-foreground-muted" aria-hidden />
            <div className="min-w-0 flex-1">
              <div className="flex gap-2 text-foreground">
                <span className="min-w-0 flex-1 truncate">{o.to || "—"}</span>
                <span className="shrink-0 text-foreground-muted">{listTime(o.updated_at, locale)}</span>
              </div>
              <div className="truncate text-foreground">{o.subject || "—"}</div>
              <div className={`truncate ${o.status === "FAILED" ? "text-danger" : "text-foreground-muted"}`}>
                {t(`compose.status.${o.status}`)}
                {o.status === "QUEUED" && o.next_attempt_at ? ` · ${t("compose.retry_at", { time: listTime(o.next_attempt_at, locale) })}` : ""}
                {o.status === "FAILED" && o.last_error ? ` · ${o.last_error}` : ""}
              </div>
            </div>
          </div>
        ))}
      </div>
    </section>
  );
  const composer = (popped) =>
    compose ? (
      <MailCompose
        key={compose.key}
        start={compose.start}
        accounts={compose.start.accounts ?? sendable}
        popped={popped}
        onTogglePop={(snap) => setCompose((prev) => ({ start: snap, popped: pane === "off" ? true : !prev.popped, key: prev.key + 1 }))}
        onClose={() => {
          setCompose(null);
          if (isOutgoing) loadOutgoing(view.type);
          refreshWorkspace();
        }}
        onSent={composeDone}
      />
    ) : null;

  return (
    <div className="flex h-[calc(100vh-15rem)] min-h-[520px] flex-col border border-border bg-surface-muted text-sm" onKeyDown={onKeyDown}>
      {/* Ribbon tabs */}
      <div role="tablist" className="flex items-end gap-0.5 border-b border-border bg-surface-muted px-1.5 pt-1">
        <span className="rounded-t-sm bg-brand px-4 py-1 text-xs font-semibold text-brand-foreground">{t("screens.inbox")}</span>
        {Object.keys(ribbon).map((key) => (
          <button
            key={key}
            role="tab"
            type="button"
            aria-selected={tab === key}
            onClick={() => setTab(key)}
            className={`rounded-t-sm border border-b-0 px-3 py-1 text-xs ${tab === key ? "border-border bg-surface text-foreground" : "border-transparent text-foreground-muted hover:text-foreground"}`}
          >
            {t(`app.tabs.${key}`)}
          </button>
        ))}
      </div>
      {/* Ribbon */}
      <div className="flex h-[88px] shrink-0 overflow-x-auto border-b border-border bg-surface">
        {ribbon[tab].map((g) => (
          <div key={g.label} className="flex shrink-0 flex-col border-r border-border px-1 pt-1">
            <div className="flex flex-1 items-start gap-0.5">
              {(g.large ?? []).map((b) => (
                <button
                  key={b.label}
                  type="button"
                  onClick={b.onClick}
                  disabled={b.disabled || (b.net && offline)}
                  title={b.net && offline ? t("offline.need") : b.title}
                  aria-pressed={b.active}
                  className={`flex h-[60px] min-w-[54px] max-w-[84px] flex-col items-center gap-0.5 rounded-sm border px-1 pt-1 text-[11px] leading-tight text-foreground disabled:opacity-40 ${b.active ? "border-brand/40 bg-brand-subtle" : "border-transparent hover:border-brand/30 hover:bg-brand-subtle"}`}
                >
                  <b.icon className={`size-6 shrink-0 ${b.tone ?? "text-foreground-muted"}`} aria-hidden />
                  <span className="text-center">{b.label}</span>
                </button>
              ))}
              {g.small?.length ? (
                // A grid, not a wrapping flex column: a third button that starts a second column widens the group instead of spilling over the next one.
                <div className={`grid auto-cols-max grid-flow-col grid-rows-[repeat(3,20px)] gap-x-1 p-0.5 ${g.box ? "rounded-sm border border-border" : ""}`}>
                  {g.small.map((b) => (
                    <button
                      key={b.label}
                      type="button"
                      onClick={b.onClick}
                      disabled={b.disabled || (b.net && offline)}
                      title={b.net && offline ? t("offline.need") : b.title}
                      className="flex h-5 items-center gap-1 rounded-sm px-1 text-[11px] whitespace-nowrap text-foreground hover:bg-brand-subtle disabled:opacity-40"
                    >
                      <b.icon className={`size-3.5 ${b.tone ?? "text-foreground-muted"}`} aria-hidden />
                      {b.label}
                    </button>
                  ))}
                </div>
              ) : null}
            </div>
            <div className="pb-0.5 text-center text-[10px] text-foreground-muted">{g.label}</div>
          </div>
        ))}
      </div>

      <div className="flex min-h-0 flex-1 gap-1 p-1">
        {/* Folder tree */}
        <nav aria-label="Folders" className="flex w-56 shrink-0 flex-col overflow-y-auto border border-border bg-surface py-1 text-xs">
          <TreeItem icon={Inbox} label={t("app.all_inboxes")} count={ws.inbox_unread} active={view.type === "inbox"} onClick={() => go({ type: "inbox", id: null })} bold />
          {ws.levels.map((l) => (
            <TreeItem
              key={l.id}
              depth={1}
              swatch={LEVEL_COLORS[l.color] ?? LEVEL_COLORS.indigo}
              label={l.name}
              count={l.unread}
              active={view.type === "level" && view.id === l.id}
              onClick={() => go({ type: "level", id: l.id })}
            />
          ))}
          <TreeItem icon={FileText} label={t("compose.drafts")} count={ws.drafts + localDrafts} square active={view.type === "drafts"} onClick={() => go({ type: "drafts", id: null })} />
          <TreeItem icon={Clock} label={t("compose.outbox")} count={ws.outbox + localSends} square active={view.type === "outbox"} onClick={() => go({ type: "outbox", id: null })} />
          {ws.mailboxes.map((m) => {
            const closed = collapsed.has(m.id);
            return (
              <div key={m.id} className="mt-1">
                <button
                  type="button"
                  onClick={() => {
                    const next = new Set(collapsed);
                    closed ? next.delete(m.id) : next.add(m.id);
                    setCollapsed(next);
                  }}
                  aria-expanded={!closed}
                  className="flex w-full items-center gap-1 px-1.5 py-1 text-left font-semibold text-foreground hover:bg-surface-muted"
                >
                  {closed ? <ChevronRight className="size-3.5" aria-hidden /> : <ChevronDown className="size-3.5" aria-hidden />}
                  <span className="min-w-0 flex-1 truncate" title={m.email}>
                    {m.display_name || m.email}
                  </span>
                </button>
                {!closed
                  ? m.folders
                      .filter((f) => f.selectable)
                      .map((f) => (
                        <TreeItem
                          key={f.id}
                          depth={1 + Math.min(f.depth, 3)}
                          icon={KIND_ICONS[f.kind] ?? Folder}
                          label={f.kind !== "other" ? t(`app.kinds.${f.kind}`) : f.name}
                          count={f.kind === "drafts" || f.kind === "junk" ? f.total : f.unread}
                          square={f.kind === "drafts" || f.kind === "junk"}
                          active={view.type === "folder" && view.id === f.id}
                          onClick={() => go({ type: "folder", id: f.id })}
                        />
                      ))
                  : null}
              </div>
            );
          })}
          <button type="button" onClick={() => setLevelsOpen(true)} className="mt-auto flex items-center gap-1.5 px-2 pt-3 pb-1 text-left text-foreground-muted hover:text-brand">
            <ListTree className="size-3.5" aria-hidden /> {t("app.b.organize")}
          </button>
        </nav>

        {/* List and reading pane */}
        <div className={`flex min-h-0 min-w-0 flex-1 gap-1 ${pane === "bottom" ? "flex-col" : "flex-row"}`}>
          {isOutgoing ? outgoingList : list}
          {pane !== "off" ? (
            <article aria-label={t("app.message")} className="flex min-h-0 min-w-0 flex-1 flex-col border border-border bg-surface">
              {compose && !compose.popped ? (
                composer(false)
              ) : (
                <MailReader
                  message={openId ? message : null}
                  loading={messageLoading}
                  kept={kept}
                  offline={offline}
                  onFile={openFile}
                  onKeep={(a) => (kept.has(a.id) ? forgetFile(a) : keepFile(a))}
                  chips={
                    <MailLinkChips
                      links={message?.links}
                      offline={offline}
                      onShowMails={(l) => go({ type: "link", id: `${l.type}:${l.ref}`, name: l.card?.token ?? l.ref })}
                      onRemove={unlink}
                    />
                  }
                  onShowPictures={() => message && open(message.id, { images: true })}
                  onOpen={(id) => open(id)}
                />
              )}
            </article>
          ) : null}
        </div>
      </div>

      {/* Status bar */}
      <footer className="flex h-6 shrink-0 flex-wrap items-center gap-4 border-t border-border bg-surface-muted px-2 text-[11px] text-foreground-muted">
        <span>{t("app.items", { n: totals.items })}</span>
        <span>{t("app.unread", { n: totals.unread })}</span>
        {localSends ? <span className="font-semibold text-warning">{t("offline.waiting_n", { n: localSends })}</span> : null}
        <span className="flex-1" />
        {offline ? (
          <span className="flex items-center gap-1 font-semibold text-warning" role="status">
            <CloudOff className="size-3.5" aria-hidden /> {t("offline.badge")}
          </span>
        ) : (
          <span className={failing ? "text-danger" : ""}>{syncing ? t("app.updating") : failing ? t("app.failed") : t("app.up_to_date")}</span>
        )}
        {lastSync ? <span>{t("app.last_sync", { time: dateTime12(lastSync, { short: true }) })}</span> : null}
      </footer>

      {compose && (compose.popped || pane === "off") ? (
        <Modal open onOpenChange={(next) => !next && setCompose(null)} title={compose.start.subject || t("compose.new")} className="max-w-5xl">
          {composer(true)}
        </Modal>
      ) : null}
      {bookOpen ? <MailAddressBook onClose={() => setBookOpen(false)} /> : null}
      {sigOpen ? <MailSignatures onClose={() => setSigOpen(false)} /> : null}
      {linkOpen && message ? <MailLinkDialog message={message} types={ws.link_types ?? []} onClose={() => setLinkOpen(false)} onLinked={setLinks} /> : null}
      {levelsOpen ? (
        <MailLevels
          levels={ws.levels}
          mailboxes={ws.mailboxes}
          onClose={() => setLevelsOpen(false)}
          onChanged={() => {
            refreshWorkspace();
          }}
        />
      ) : null}
      {moveOpen && first ? (
        <Modal open onOpenChange={(next) => !next && setMoveOpen(false)} title={t("app.move_to")} className="max-w-md">
          <div className="flex flex-col gap-3">
            <Select
              value={moveTarget}
              onValueChange={setMoveTarget}
              placeholder={t("app.pick_folder")}
              options={(ws.mailboxes.find((m) => m.email === first.mailbox)?.folders ?? []).filter((f) => f.selectable).map((f) => ({ value: f.id, label: f.kind !== "other" ? t(`app.kinds.${f.kind}`) : f.name }))}
            />
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setMoveOpen(false)}>
                {t("cancel")}
              </Button>
              <Button
                disabled={!moveTarget || busy}
                onClick={() => {
                  setMoveOpen(false);
                  move(moveTarget, t("app.moved"));
                  setMoveTarget("");
                }}
              >
                <FolderInput /> {t("app.b.move")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}
    </div>
  );
}

/** One line of the folder tree: an icon or a level's colour, the name, and its count — (3) unread in blue, [3] in all for Drafts and Junk. */
function TreeItem({ icon: Icon, swatch, label, count, active, onClick, depth = 0, bold = false, square = false }) {
  return (
    <button
      type="button"
      onClick={onClick}
      aria-current={active ? "true" : undefined}
      className={`flex w-full items-center gap-1.5 border py-1 pr-2 text-left ${active ? "border-brand/40 bg-brand-subtle" : "border-transparent hover:bg-surface-muted"}`}
      style={{ paddingLeft: `${8 + depth * 14}px` }}
    >
      {swatch ? <span className="size-3 shrink-0" style={{ background: swatch }} aria-hidden /> : Icon ? <Icon className="size-3.5 shrink-0 text-foreground-muted" aria-hidden /> : null}
      <span className={`min-w-0 flex-1 truncate ${bold || count > 0 ? "font-semibold text-foreground" : "text-foreground"}`}>{label}</span>
      {count > 0 ? <span className={square ? "text-foreground" : "font-semibold text-brand"}>{square ? `[${count}]` : `(${count})`}</span> : null}
    </button>
  );
}

export { MailApp };
