"use client";

import { useState, useTransition } from "react";
import { Plus, Trash2 } from "lucide-react";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Checkbox } from "@/components/ui/checkbox";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { mailSaveLevel, mailDeleteLevel } from "@/app/(app)/mail/actions";

const LEVEL_COLORS = { indigo: "#6366f1", green: "#16a34a", amber: "#d97706", sky: "#0284c7", rose: "#e11d48", violet: "#7c3aed", slate: "#64748b" };

/**
 * Mail (AnnotechERP 40, step 3): Organize Levels — the person's own groups of
 * their mailboxes (Norban's Levels), each with a name, a colour and its
 * mailboxes. Only they see them; they show under Inbox.
 *
 * @param {{ levels: object[], mailboxes: object[], onClose: () => void, onChanged: () => void }} props
 */
function MailLevels({ levels, mailboxes, onClose, onChanged }) {
  const t = useT("mail");
  const toast = useToastManager();
  const [busy, startTransition] = useTransition();
  const [editing, setEditing] = useState(levels[0] ? { ...levels[0] } : { name: "", color: "indigo", account_ids: [] });

  function save() {
    startTransition(async () => {
      const res = await mailSaveLevel({ id: editing.id, name: editing.name, color: editing.color, account_ids: editing.account_ids });
      if (res.status !== "ok") {
        toast.add({ title: Object.values(res.errors ?? {})[0]?.[0] ?? res.message, type: "danger" });
        return;
      }
      toast.add({ title: t("app.level.saved"), type: "success" });
      setEditing({ ...editing, id: editing.id ?? res.data.id });
      onChanged();
    });
  }

  function remove() {
    startTransition(async () => {
      const res = await mailDeleteLevel(editing.id);
      if (res.status !== "ok") {
        toast.add({ title: res.message, type: "danger" });
        return;
      }
      toast.add({ title: t("app.level.removed"), type: "success" });
      setEditing({ name: "", color: "indigo", account_ids: [] });
      onChanged();
    });
  }

  return (
    <Modal open onOpenChange={(next) => !next && onClose()} title={t("app.level.title")} description={t("app.level.hint")} className="max-w-3xl">
      <div className="grid gap-4 md:grid-cols-[14rem_minmax(0,1fr)]">
        <div className="flex flex-col gap-1 border-border md:border-r md:pr-3">
          {levels.length === 0 ? <p className="text-sm text-foreground-muted">{t("app.level.none")}</p> : null}
          {levels.map((l) => (
            <button
              key={l.id}
              type="button"
              onClick={() => setEditing({ ...l })}
              className={`flex items-center gap-2 rounded-sm px-2 py-1.5 text-left text-sm ${editing.id === l.id ? "bg-brand-subtle font-semibold" : "hover:bg-surface-muted"}`}
            >
              <span className="size-3 shrink-0" style={{ background: LEVEL_COLORS[l.color] ?? LEVEL_COLORS.indigo }} aria-hidden />
              <span className="min-w-0 flex-1 truncate">{l.name}</span>
            </button>
          ))}
          <Button variant="outline" size="sm" className="mt-2" onClick={() => setEditing({ name: "", color: "indigo", account_ids: [] })}>
            <Plus /> {t("app.level.new")}
          </Button>
        </div>
        <div className="flex flex-col gap-3 text-sm">
          <label className="flex flex-col gap-1.5 font-semibold">
            {t("app.level.name")} *
            <Input value={editing.name} maxLength={60} onChange={(e) => setEditing({ ...editing, name: e.target.value })} placeholder="Accounts" />
          </label>
          <fieldset className="flex flex-col gap-1.5">
            <legend className="mb-1 font-semibold">{t("app.level.color")}</legend>
            <div className="flex flex-wrap gap-2">
              {Object.entries(LEVEL_COLORS).map(([key, hex]) => (
                <button
                  key={key}
                  type="button"
                  aria-label={key}
                  aria-pressed={editing.color === key}
                  onClick={() => setEditing({ ...editing, color: key })}
                  className={`size-7 rounded-sm border-2 ${editing.color === key ? "border-foreground" : "border-transparent"}`}
                  style={{ background: hex }}
                />
              ))}
            </div>
          </fieldset>
          <fieldset className="flex flex-col gap-1">
            <legend className="mb-1 font-semibold">{t("app.level.mailboxes")}</legend>
            <div className="flex max-h-60 flex-col overflow-y-auto rounded-sm border border-border">
              {mailboxes.map((m) => (
                <label key={m.id} className="flex items-center gap-2 border-b border-border px-2 py-1.5 last:border-b-0">
                  <Checkbox
                    checked={editing.account_ids.includes(m.id)}
                    onCheckedChange={(v) =>
                      setEditing({ ...editing, account_ids: v ? [...editing.account_ids, m.id] : editing.account_ids.filter((x) => x !== m.id) })
                    }
                  />
                  <span className="font-mono text-xs">{m.email}</span>
                  {m.display_name ? <span className="text-foreground-muted">— {m.display_name}</span> : null}
                </label>
              ))}
            </div>
          </fieldset>
          <div className="flex justify-between gap-2">
            {editing.id ? (
              <Button variant="outline" onClick={remove} disabled={busy}>
                <Trash2 /> {t("app.level.delete")}
              </Button>
            ) : (
              <span />
            )}
            <div className="flex gap-2">
              <Button variant="outline" onClick={onClose}>
                {t("close")}
              </Button>
              <Button onClick={save} disabled={busy || !editing.name.trim()}>
                {t("app.level.save")}
              </Button>
            </div>
          </div>
        </div>
      </div>
    </Modal>
  );
}

export { MailLevels, LEVEL_COLORS };
