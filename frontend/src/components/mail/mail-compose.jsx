"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { Bold, Eraser, Italic, Link2, List, ListOrdered, Maximize2, Minimize2, Paperclip, Save, Send, Trash2, Underline, X } from "lucide-react";
import { Button } from "@/components/ui/button";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { quiet } from "@/lib/busy";
import { mailSaveDraft, mailSend, mailDeleteOutgoing, mailDropUpload, mailSuggest, mailSignatures } from "@/app/(app)/mail/actions";
import { useOnline, reach, keepPending, dropPending, holdPending, releasePending } from "@/lib/mail-offline";

const MAX_FILE = 150 * 1048576;
const EMAIL = /^[^\s@<>()]+@[^\s@<>()]+\.[^\s@<>()]+$/;

function size(bytes) {
  if (!bytes) return "";
  if (bytes < 1048576) return `${Math.max(1, Math.round(bytes / 1024))} KB`;
  return `${(bytes / 1048576).toFixed(1)} MB`;
}

/** "Rafiq Hasan <rafiq@x.test>" or "rafiq@x.test" → { name, email }, or null. */
function parseAddress(text) {
  const t = text.trim().replace(/[;,]+$/, "");
  const m = t.match(/^"?([^"<]*)"?\s*<([^>]+)>$/);
  const email = (m ? m[2] : t).trim().toLowerCase();
  if (!EMAIL.test(email)) return null;
  return { name: m ? m[1].trim() || null : null, email };
}

/**
 * One address line (To, Cc, Bcc): people as chips; typing asks for
 * suggestions — one's address book, the company's people, whoever one's
 * mailboxes mailed with; Enter, comma or leaving the box makes a chip of an
 * address; Backspace on an empty box takes the last chip back.
 */
function AddressField({ label, people, onChange, t, autoFocus = false }) {
  const [text, setText] = useState("");
  const [hits, setHits] = useState([]);
  const [focus, setFocus] = useState(false);

  useEffect(() => {
    const q = text.trim();
    if (q.length < 2) {
      queueMicrotask(() => setHits([]));
      return undefined;
    }
    let gone = false;
    const timer = setTimeout(async () => {
      const res = await quiet(() => mailSuggest(q)).catch(() => ({ status: "offline" }));
      if (!gone && res.status === "ok") setHits(res.data.filter((h) => !people.some((p) => p.email === h.email)));
    }, 250);
    return () => {
      gone = true;
      clearTimeout(timer);
    };
  }, [text, people]);

  function add(person) {
    if (!person || people.some((p) => p.email === person.email)) return;
    onChange([...people, person]);
    setText("");
    setHits([]);
  }
  function commit() {
    for (const part of text.split(/[;,]/)) {
      const parsed = parseAddress(part);
      if (parsed) add(parsed);
    }
  }

  return (
    <div className="relative flex min-h-8 items-center gap-2 border-b border-border px-2">
      <span className="w-12 shrink-0 text-xs text-foreground-muted">{label}</span>
      <div className="flex min-w-0 flex-1 flex-wrap items-center gap-1 py-1">
        {people.map((p) => (
          <span key={p.email} className="flex items-center gap-1 rounded-sm bg-brand-subtle px-1.5 py-0.5 text-xs text-brand-hover" title={p.email}>
            {p.name || p.email}
            <button type="button" aria-label={`${t("compose.discard")} ${p.email}`} onClick={() => onChange(people.filter((x) => x.email !== p.email))}>
              <X className="size-3" aria-hidden />
            </button>
          </span>
        ))}
        <input
          value={text}
          autoFocus={autoFocus}
          aria-label={label}
          placeholder={people.length ? "" : t("compose.add_people")}
          onChange={(e) => setText(e.target.value)}
          onFocus={() => setFocus(true)}
          onBlur={() => {
            setTimeout(() => setFocus(false), 150);
            commit();
          }}
          onKeyDown={(e) => {
            if ((e.key === "Enter" || e.key === "," || e.key === ";") && text.trim()) {
              e.preventDefault();
              hits[0] && !parseAddress(text) ? add(hits[0]) : commit();
            } else if (e.key === "Backspace" && !text && people.length) {
              onChange(people.slice(0, -1));
            }
          }}
          className="min-w-32 flex-1 bg-transparent py-0.5 text-sm text-foreground outline-none"
        />
      </div>
      {focus && hits.length ? (
        <ul className="absolute top-full left-14 z-20 mt-0.5 w-80 overflow-hidden rounded-sm border border-border bg-surface text-sm shadow-md">
          {hits.map((h) => (
            <li key={h.email}>
              <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => add({ name: h.name, email: h.email })} className="flex w-full flex-col px-2 py-1 text-left hover:bg-brand-subtle">
                <span className="text-foreground">{h.name || h.email}</span>
                {h.name ? <span className="text-xs text-foreground-muted">{h.email}</span> : null}
              </button>
            </li>
          ))}
        </ul>
      ) : null}
    </div>
  );
}

/**
 * Mail (AnnotechERP 40, step 4): writing a mail — New, Reply, Reply All,
 * Forward or a saved draft — in the reading pane or popped out. From (when
 * more than one mailbox may send), To / Cc / Bcc with suggestions, the
 * subject, a small editor (bold, italic, underline, lists, link, clear),
 * the signature, files (button or drop; up to 150 MB each, streamed with a
 * progress bar; past the server's limit they go as a link), the original's
 * attachments on a forward. Saved as a draft every 15 seconds while written.
 *
 * @param {{ start: object, accounts: object[], popped: boolean, onTogglePop: (snapshot: object) => void, onClose: () => void, onSent: () => void }} props
 */
function MailCompose({ start, accounts, popped, onTogglePop, onClose, onSent }) {
  const t = useT("mail");
  const toast = useToastManager();
  const editor = useRef(null);
  // The draft's id and the save under way, kept outside render: the 15-second save and a click on
  // Save draft can meet, and a second save must not start a second draft before the first has its id.
  const idRef = useRef(start.id ?? null);
  const inflight = useRef(null);
  // Step 5: offline, the mail is kept in this browser under this key (and sent from the Outbox once online).
  const [localKey] = useState(() => start.local_key ?? `c-${crypto.randomUUID()}`);
  const online = useOnline();
  const [keptHere, setKeptHere] = useState(false);
  useEffect(() => {
    holdPending(localKey);
    return () => releasePending(localKey);
  }, [localKey]);
  const [draft, setDraft] = useState(() => ({
    id: start.id ?? null,
    mail_account_id: start.mail_account_id,
    mode: start.mode,
    source_message_id: start.source_message_id ?? null,
    to: start.to ?? [],
    cc: start.cc ?? [],
    bcc: start.bcc ?? [],
    subject: start.subject ?? "",
    uploads: start.uploads ?? [],
    forward: start.forward_attachments ?? [],
    in_reply_to: start.in_reply_to ?? null,
    references: start.references ?? null,
  }));
  const [showBcc, setShowBcc] = useState((start.bcc ?? []).length > 0);
  const [dirty, setDirty] = useState(false);
  const [savedAt, setSavedAt] = useState(null);
  const [busy, setBusy] = useState(false);
  const [progress, setProgress] = useState(null); // { name, p }
  const [signatures, setSignatures] = useState(null);
  const [dragging, setDragging] = useState(false);

  // The body is written once into the editor (the quote and signature on a new reply); after that it is the editor's own.
  useEffect(() => {
    if (!editor.current) return;
    editor.current.innerHTML = start.html ?? `<p><br></p>${start.signature_html ? `<div data-signature="1">${start.signature_html}</div>` : ""}${start.quote_html ?? ""}`;
    // A reply is written above the quote: the caret starts on the first line (To has the focus on New and Forward).
    if (start.mode === "REPLY" || start.mode === "REPLY_ALL") {
      const box = editor.current;
      // After the pane has painted: focus set during the same commit is lost to the ribbon button that opened the reply.
      requestAnimationFrame(() => {
        if (!box.isConnected) return;
        box.focus();
        const range = document.createRange();
        range.setStart(box.firstChild ?? box, 0);
        range.collapse(true);
        window.getSelection()?.removeAllRanges();
        window.getSelection()?.addRange(range);
      });
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps -- written once, when the mail opens
  }, []);

  const set = (patch) => {
    setDraft((d) => ({ ...d, ...patch }));
    setDirty(true);
  };

  const payload = useCallback(
    () => ({
      id: idRef.current ?? undefined,
      mail_account_id: draft.mail_account_id,
      mode: draft.mode,
      source_message_id: draft.source_message_id ?? undefined,
      to: draft.to,
      cc: draft.cc,
      bcc: showBcc ? draft.bcc : [],
      subject: draft.subject,
      html: editor.current?.innerHTML ?? "",
      upload_ids: draft.uploads.map((u) => u.id),
      forward_attachment_ids: draft.forward.map((a) => a.id),
      in_reply_to: draft.in_reply_to ?? undefined,
      references: draft.references ?? undefined,
    }),
    [draft, showBcc],
  );

  /** Everything as it stands, to carry the mail across when it pops out or back in (the editor is made anew there). */
  const snapshot = () => ({
    ...start,
    local_key: localKey,
    id: idRef.current,
    mail_account_id: draft.mail_account_id,
    mode: draft.mode,
    source_message_id: draft.source_message_id,
    to: draft.to,
    cc: draft.cc,
    bcc: draft.bcc,
    subject: draft.subject,
    uploads: draft.uploads,
    forward_attachments: draft.forward,
    in_reply_to: draft.in_reply_to,
    references: draft.references,
    html: editor.current?.innerHTML ?? "",
  });

  const save = useCallback(() => {
    if (inflight.current) return inflight.current;
    inflight.current = (async () => {
      const body = payload();
      const res = await reach(() => mailSaveDraft(body));
      if (res.status === "ok") {
        idRef.current = res.data.id;
        setDraft((d) => ({ ...d, id: res.data.id }));
        setDirty(false);
        setKeptHere(false);
        setSavedAt(new Date());
        dropPending(localKey);
      } else if (res.status === "offline") {
        // Kept in this browser; still "dirty", so the next save once online gives it to the server.
        await keepPending(localKey, "draft", body, { start: snapshot() });
        setKeptHere(true);
        setSavedAt(new Date());
      }
      inflight.current = null;
      return res;
    })();
    return inflight.current;
    // eslint-disable-next-line react-hooks/exhaustive-deps -- snapshot reads the same draft state payload does
  }, [payload, localKey]);

  useEffect(() => {
    if (!dirty) return undefined;
    const timer = setTimeout(save, online ? 15000 : 3000);
    return () => clearTimeout(timer);
  }, [dirty, save, online]);

  async function send() {
    if (!draft.to.length) {
      toast.add({ title: t("compose.needs_to"), type: "warning" });
      return;
    }
    if (!draft.subject.trim() && !window.confirm(t("compose.no_subject"))) return;
    setBusy(true);
    if (inflight.current) await inflight.current; // a save under way gives the draft its id first
    const body = payload();
    const res = await reach(() => mailSend(body));
    setBusy(false);
    if (res.status === "offline") {
      // To the Outbox in this browser: it goes as soon as the server answers again.
      releasePending(localKey);
      await keepPending(localKey, "send", body, { start: snapshot() });
      toast.add({ title: t("offline.queued"), type: "info" });
      onSent();
      return;
    }
    if (res.status !== "ok") {
      toast.add({ title: Object.values(res.errors ?? {})[0]?.[0] ?? res.message, type: "danger" });
      return;
    }
    dropPending(localKey);
    toast.add({ title: t("compose.sending"), type: "info" });
    onSent();
  }

  async function discard() {
    if ((dirty || idRef.current) && !window.confirm(t("compose.discard_confirm"))) return;
    if (inflight.current) await inflight.current;
    await dropPending(localKey);
    if (idRef.current) {
      const res = await reach(() => mailDeleteOutgoing(idRef.current));
      if (res.status === "offline") toast.add({ title: t("offline.draft_stays"), type: "info" });
    }
    onClose();
  }

  function upload(files) {
    if (!online) {
      toast.add({ title: t("offline.no_files"), type: "warning" });
      return;
    }
    for (const file of files) {
      if (file.size > MAX_FILE) {
        toast.add({ title: t("compose.too_big", { name: file.name }), type: "danger" });
        continue;
      }
      const form = new FormData();
      form.append("file", file);
      const xhr = new XMLHttpRequest();
      xhr.open("POST", "/api/mail/uploads");
      xhr.setRequestHeader("Accept", "application/json");
      xhr.upload.onprogress = (e) => e.lengthComputable && setProgress({ name: file.name, p: Math.round((e.loaded / e.total) * 100) });
      xhr.onload = () => {
        setProgress(null);
        try {
          const body = JSON.parse(xhr.responseText);
          if (xhr.status >= 200 && xhr.status < 300) {
            set({});
            setDraft((d) => ({ ...d, uploads: [...d.uploads, body.data] }));
          } else {
            toast.add({ title: body.message ?? file.name, type: "danger" });
          }
        } catch {
          toast.add({ title: file.name, type: "danger" });
        }
      };
      xhr.onerror = () => {
        setProgress(null);
        toast.add({ title: file.name, type: "danger" });
      };
      xhr.send(form);
    }
  }

  function exec(command, value) {
    editor.current?.focus();
    document.execCommand(command, false, value);
    setDirty(true);
  }

  async function chooseSignature(id) {
    const list = signatures ?? (await reach(() => mailSignatures())).data ?? [];
    setSignatures(list);
    const html = list.find((s) => s.id === id)?.html ?? "";
    const host = editor.current?.querySelector("[data-signature]");
    if (host) host.innerHTML = html;
    else if (editor.current) editor.current.insertAdjacentHTML("afterbegin", `<p><br></p><div data-signature="1">${html}</div>`);
    setDirty(true);
  }

  const title = { NEW: t("compose.new"), REPLY: t("compose.reply"), REPLY_ALL: t("compose.reply_all"), FORWARD: t("compose.forward") }[draft.mode];

  return (
    <div
      className={`relative flex min-h-0 flex-1 flex-col bg-surface ${popped ? "h-[78vh]" : ""}`}
      onDragOver={(e) => {
        e.preventDefault();
        setDragging(true);
      }}
      onDragLeave={() => setDragging(false)}
      onDrop={(e) => {
        e.preventDefault();
        setDragging(false);
        upload([...e.dataTransfer.files]);
      }}
    >
      {/* Command bar */}
      <div className="flex flex-wrap items-center gap-1.5 border-b border-border px-2 py-1.5">
        <Button size="sm" onClick={send} disabled={busy}>
          <Send /> {t("compose.send")}
        </Button>
        <Button size="sm" variant="outline" onClick={save} disabled={busy}>
          <Save /> {t("compose.save")}
        </Button>
        <Button size="sm" variant="outline" onClick={discard} disabled={busy}>
          <Trash2 /> {t("compose.discard")}
        </Button>
        <span className="ml-1 text-sm font-semibold text-foreground">{title}</span>
        <span className="flex-1" />
        {savedAt ? (
          <span className="text-xs text-foreground-muted">
            {t(keptHere ? "offline.saved_here" : "compose.saved", { time: savedAt.toLocaleTimeString("en-US", { hour: "numeric", minute: "2-digit", hour12: true, timeZone: "Asia/Dhaka" }) })}
          </span>
        ) : null}
        <Button size="sm" variant="ghost" onClick={() => onTogglePop(snapshot())} aria-label={popped ? t("compose.pop_in") : t("compose.pop_out")}>
          {popped ? <Minimize2 /> : <Maximize2 />} {popped ? t("compose.pop_in") : t("compose.pop_out")}
        </Button>
      </div>

      {/* Header fields */}
      {accounts.length > 1 ? (
        <label className="flex h-8 items-center gap-2 border-b border-border px-2 text-xs text-foreground-muted">
          <span className="w-12 shrink-0">{t("compose.from")}</span>
          <select value={draft.mail_account_id} onChange={(e) => set({ mail_account_id: e.target.value })} className="h-6 flex-1 rounded-sm border border-border bg-surface text-sm text-foreground">
            {accounts.map((a) => (
              <option key={a.id} value={a.id}>
                {a.display_name ? `${a.display_name} <${a.email}>` : a.email}
              </option>
            ))}
          </select>
        </label>
      ) : null}
      <AddressField label={t("compose.to")} people={draft.to} onChange={(to) => set({ to })} t={t} autoFocus={draft.mode === "NEW" || draft.mode === "FORWARD"} />
      <div className="flex">
        <div className="min-w-0 flex-1">
          <AddressField label={t("compose.cc")} people={draft.cc} onChange={(cc) => set({ cc })} t={t} />
        </div>
        {!showBcc ? (
          <button type="button" onClick={() => setShowBcc(true)} className="border-b border-border px-2 text-xs text-brand">
            {t("compose.show_bcc")}
          </button>
        ) : null}
      </div>
      {showBcc ? <AddressField label={t("compose.bcc")} people={draft.bcc} onChange={(bcc) => set({ bcc })} t={t} /> : null}
      <label className="flex h-8 items-center gap-2 border-b border-border px-2">
        <span className="w-12 shrink-0 text-xs text-foreground-muted">{t("compose.subject")}</span>
        <input value={draft.subject} maxLength={998} onChange={(e) => set({ subject: e.target.value })} className="min-w-0 flex-1 bg-transparent text-sm text-foreground outline-none" />
      </label>

      {/* Toolbar */}
      <div className="flex flex-wrap items-center gap-0.5 border-b border-border px-1.5 py-1">
        {[
          [Bold, "bold", t("compose.bold")],
          [Italic, "italic", t("compose.italic")],
          [Underline, "underline", t("compose.underline")],
          [List, "insertUnorderedList", t("compose.bullets")],
          [ListOrdered, "insertOrderedList", t("compose.numbers")],
        ].map(([Icon, cmd, label]) => (
          <button key={cmd} type="button" title={label} aria-label={label} onMouseDown={(e) => e.preventDefault()} onClick={() => exec(cmd)} className="rounded-sm p-1 text-foreground-muted hover:bg-brand-subtle hover:text-foreground">
            <Icon className="size-4" aria-hidden />
          </button>
        ))}
        <button
          type="button"
          title={t("compose.link")}
          aria-label={t("compose.link")}
          onMouseDown={(e) => e.preventDefault()}
          onClick={() => {
            const url = window.prompt(t("compose.link_prompt"), "https://");
            if (url && /^(https?:|mailto:)/i.test(url)) exec("createLink", url);
          }}
          className="rounded-sm p-1 text-foreground-muted hover:bg-brand-subtle hover:text-foreground"
        >
          <Link2 className="size-4" aria-hidden />
        </button>
        <button type="button" title={t("compose.clear")} aria-label={t("compose.clear")} onMouseDown={(e) => e.preventDefault()} onClick={() => exec("removeFormat")} className="rounded-sm p-1 text-foreground-muted hover:bg-brand-subtle hover:text-foreground">
          <Eraser className="size-4" aria-hidden />
        </button>
        <span className="mx-1 h-5 w-px bg-border" aria-hidden />
        <select
          aria-label={t("compose.signature")}
          defaultValue=""
          onFocus={async () => {
            if (signatures === null) {
              const res = await reach(() => mailSignatures());
              setSignatures(res.status === "ok" ? res.data : []);
            }
          }}
          onChange={(e) => chooseSignature(e.target.value)}
          className="h-6 rounded-sm border border-border bg-surface px-1 text-xs text-foreground"
        >
          <option value="">{t("compose.signature")}</option>
          <option value="__none">{t("compose.no_signature")}</option>
          {(signatures ?? []).map((s) => (
            <option key={s.id} value={s.id}>
              {s.name}
            </option>
          ))}
        </select>
        <span className="flex-1" />
        <label
          title={online ? undefined : t("offline.no_files")}
          className={`flex items-center gap-1 rounded-sm px-1.5 py-0.5 text-xs text-foreground ${online ? "cursor-pointer hover:bg-brand-subtle" : "cursor-not-allowed opacity-40"}`}
        >
          <Paperclip className="size-3.5" aria-hidden /> {t("compose.attach")}
          <input type="file" multiple disabled={!online} className="sr-only" onChange={(e) => upload([...e.target.files])} />
        </label>
      </div>

      {/* Files */}
      {draft.uploads.length || draft.forward.length || progress ? (
        <div className="flex flex-wrap items-center gap-1 border-b border-border px-2 py-1 text-xs">
          {draft.forward.map((a) => (
            <span key={a.id} className="flex items-center gap-1 rounded-sm border border-border bg-surface-muted px-1.5 py-0.5" title={t("compose.forwarded")}>
              <Paperclip className="size-3" aria-hidden /> {a.filename} ({size(a.size)})
              <button type="button" aria-label={`${t("compose.discard")} ${a.filename}`} onClick={() => set({ forward: draft.forward.filter((x) => x.id !== a.id) })}>
                <X className="size-3" aria-hidden />
              </button>
            </span>
          ))}
          {draft.uploads.map((u) => (
            <span key={u.id} className="flex items-center gap-1 rounded-sm border border-border px-1.5 py-0.5">
              <Paperclip className="size-3" aria-hidden /> {u.filename} ({size(u.size)})
              <button
                type="button"
                aria-label={`${t("compose.discard")} ${u.filename}`}
                onClick={() => {
                  set({ uploads: draft.uploads.filter((x) => x.id !== u.id) });
                  quiet(() => mailDropUpload(u.id));
                }}
              >
                <X className="size-3" aria-hidden />
              </button>
            </span>
          ))}
          {progress ? <span className="text-foreground-muted">{t("compose.uploading", { name: progress.name, p: progress.p })}</span> : null}
          <span className="w-full text-[11px] text-foreground-muted">{t("compose.link_hint")}</span>
        </div>
      ) : null}

      {/* Body */}
      <div
        ref={editor}
        contentEditable
        suppressContentEditableWarning
        role="textbox"
        aria-multiline="true"
        aria-label={t("compose.new")}
        onInput={() => setDirty(true)}
        className="min-h-40 flex-1 overflow-y-auto px-4 py-3 text-sm leading-relaxed text-foreground outline-none [&_a]:text-brand [&_a]:underline [&_blockquote]:border-l-2 [&_blockquote]:border-border [&_blockquote]:pl-3 [&_ol]:list-decimal [&_ol]:pl-6 [&_ul]:list-disc [&_ul]:pl-6"
        style={{ fontFamily: "Calibri, 'Segoe UI', 'Anek Bangla', sans-serif" }}
      />
      {dragging ? (
        <div className="pointer-events-none absolute inset-0 flex items-center justify-center border-2 border-dashed border-brand bg-brand-subtle/80 text-sm font-semibold text-brand-hover">{t("compose.drop")}</div>
      ) : null}
    </div>
  );
}

export { MailCompose };
