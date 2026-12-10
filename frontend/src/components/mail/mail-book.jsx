"use client";

import { useEffect, useState, useTransition } from "react";
import { Plus, Trash2 } from "lucide-react";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { Checkbox } from "@/components/ui/checkbox";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { quiet } from "@/lib/busy";
import { mailContacts, mailSaveContact, mailDeleteContact, mailSignatures, mailSaveSignature, mailDeleteSignature } from "@/app/(app)/mail/actions";

const firstError = (res) => Object.values(res.errors ?? {})[0]?.[0] ?? res.message;

/**
 * A list on the left, the chosen entry's form on the right — the shape of
 * both the Address Book and Signatures (Mail, AnnotechERP 40, step 4).
 */
function ListEditor({ title, hint, rows, empty, label, blank, fields, onSave, onDelete, onClose, t, newLabel }) {
  const [editing, setEditing] = useState(rows[0] ?? blank);
  const [busy, startTransition] = useTransition();
  const run = (fn) => startTransition(fn);

  return (
    <Modal open onOpenChange={(next) => !next && onClose()} title={title} description={hint} className="max-w-3xl">
      <div className="grid gap-4 md:grid-cols-[15rem_minmax(0,1fr)]">
        <div className="flex max-h-[60vh] flex-col gap-1 overflow-y-auto border-border md:border-r md:pr-3">
          {rows.length === 0 ? <p className="text-sm text-foreground-muted">{empty}</p> : null}
          {rows.map((r) => (
            <button key={r.id} type="button" onClick={() => setEditing(r)} className={`rounded-sm px-2 py-1.5 text-left text-sm ${editing.id === r.id ? "bg-brand-subtle font-semibold" : "hover:bg-surface-muted"}`}>
              {label(r)}
            </button>
          ))}
          <Button variant="outline" size="sm" className="mt-2" onClick={() => setEditing(blank)}>
            <Plus /> {newLabel}
          </Button>
        </div>
        <div className="flex flex-col gap-3 text-sm">
          {fields(editing, (patch) => setEditing({ ...editing, ...patch }))}
          <div className="flex justify-between gap-2">
            {editing.id ? (
              <Button variant="outline" disabled={busy} onClick={() => run(() => onDelete(editing).then(() => setEditing(blank)))}>
                <Trash2 /> {t("book.delete")}
              </Button>
            ) : (
              <span />
            )}
            <div className="flex gap-2">
              <Button variant="outline" onClick={onClose}>
                {t("close")}
              </Button>
              <Button disabled={busy} onClick={() => run(() => onSave(editing).then((id) => id && setEditing({ ...editing, id })))}>
                {t("book.save")}
              </Button>
            </div>
          </div>
        </div>
      </div>
    </Modal>
  );
}

/** One's own address book: name, email, organisation, phone, notes. */
function MailAddressBook({ onClose }) {
  const t = useT("mail");
  const toast = useToastManager();
  const [rows, setRows] = useState(null);
  const load = async () => {
    const res = await quiet(() => mailContacts());
    setRows(res.status === "ok" ? res.data : []);
  };
  useEffect(() => {
    queueMicrotask(load);
  }, []);
  if (rows === null) return null;

  return (
    <ListEditor
      key={rows.length}
      t={t}
      title={t("book.title")}
      hint={t("book.hint")}
      rows={rows}
      empty={t("book.empty")}
      newLabel={t("book.new")}
      label={(r) => (
        <>
          <span className="block">{r.name || r.email}</span>
          {r.name ? <span className="block text-xs font-normal text-foreground-muted">{r.email}</span> : null}
        </>
      )}
      blank={{ name: "", email: "", organisation: "", phone: "", notes: "" }}
      fields={(c, set) => (
        <>
          {["name", "email", "organisation", "phone"].map((f) => (
            <label key={f} className="flex flex-col gap-1.5 font-semibold">
              {t(`book.${f}`)}
              {f === "email" ? " *" : ""}
              <Input value={c[f] ?? ""} type={f === "email" ? "email" : "text"} onChange={(e) => set({ [f]: e.target.value })} />
            </label>
          ))}
          <label className="flex flex-col gap-1.5 font-semibold">
            {t("book.notes")}
            <Textarea rows={3} value={c.notes ?? ""} onChange={(e) => set({ notes: e.target.value })} />
          </label>
        </>
      )}
      onSave={async (c) => {
        const res = await quiet(() => mailSaveContact(c));
        if (res.status !== "ok") {
          toast.add({ title: firstError(res), type: "danger" });
          return null;
        }
        toast.add({ title: t("book.saved"), type: "success" });
        await load();
        return res.data.id;
      }}
      onDelete={async (c) => {
        await quiet(() => mailDeleteContact(c.id));
        await load();
      }}
      onClose={onClose}
    />
  );
}

/** One's own signatures; one may go under new mail, one under replies and forwards. */
function MailSignatures({ onClose }) {
  const t = useT("mail");
  const toast = useToastManager();
  const [rows, setRows] = useState(null);
  const load = async () => {
    const res = await quiet(() => mailSignatures());
    setRows(res.status === "ok" ? res.data : []);
  };
  useEffect(() => {
    queueMicrotask(load);
  }, []);
  if (rows === null) return null;

  return (
    <ListEditor
      key={rows.map((r) => `${r.id}${r.for_new}${r.for_reply}`).join()}
      t={t}
      title={t("sig.title")}
      hint={t("sig.hint")}
      rows={rows}
      empty={t("sig.empty")}
      newLabel={t("sig.new")}
      label={(r) => r.name}
      blank={{ name: "", html: "", for_new: false, for_reply: false }}
      fields={(s, set) => (
        <>
          <label className="flex flex-col gap-1.5 font-semibold">
            {t("sig.name")} *
            <Input value={s.name} maxLength={60} onChange={(e) => set({ name: e.target.value })} />
          </label>
          <label className="flex flex-col gap-1.5 font-semibold">
            {t("sig.text")} *
            {/* Written as plain lines; each line becomes a line of the signature. */}
            <Textarea
              rows={6}
              value={(s.html ?? "").replace(/<br\s*\/?>/gi, "\n").replace(/<\/p>\s*<p>/gi, "\n").replace(/<[^>]+>/g, "")}
              onChange={(e) => set({ html: `<p>${e.target.value.split("\n").map((l) => l.replace(/[&<>]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;" })[c])).join("<br>")}</p>` })}
              placeholder={"Rafiq Hasan\nMerchandising · Norban Group\n+880 1XXX-XXXXXX"}
            />
          </label>
          <label className="flex items-center gap-2">
            <Checkbox checked={s.for_new} onCheckedChange={(v) => set({ for_new: Boolean(v) })} /> {t("sig.for_new")}
          </label>
          <label className="flex items-center gap-2">
            <Checkbox checked={s.for_reply} onCheckedChange={(v) => set({ for_reply: Boolean(v) })} /> {t("sig.for_reply")}
          </label>
        </>
      )}
      onSave={async (s) => {
        const res = await quiet(() => mailSaveSignature(s));
        if (res.status !== "ok") {
          toast.add({ title: firstError(res), type: "danger" });
          return null;
        }
        toast.add({ title: t("sig.saved"), type: "success" });
        await load();
        return res.data.id;
      }}
      onDelete={async (s) => {
        await quiet(() => mailDeleteSignature(s.id));
        await load();
      }}
      onClose={onClose}
    />
  );
}

export { MailAddressBook, MailSignatures };
