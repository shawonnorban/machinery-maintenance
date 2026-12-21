"use client";

import { useState, useTransition } from "react";
import { Plus, Trash2, X } from "lucide-react";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { mailSaveLevel, mailDeleteLevel } from "@/app/(app)/mail/actions";

const RULE_FIELDS = ["from", "subject", "to"];

const LEVEL_COLORS = { indigo: "#6366f1", green: "#16a34a", amber: "#d97706", sky: "#0284c7", rose: "#e11d48", violet: "#7c3aed", slate: "#64748b" };

/**
 * Mail (AnnotechERP 40; the user, 2026-12-21): Organize Levels — the
 * person's own filters over their Inbox, each a name, a colour and rules: a
 * mail from a sender or domain, with a word in its subject, or sent to an
 * address shows in the level, and stays in the Inbox too. Mails can also be
 * added by hand (dragged onto the level, or Move). Only they see them.
 *
 * @param {{ levels: object[], onClose: () => void, onChanged: (removed?: string) => void }} props
 */
function MailLevels({ levels, onClose, onChanged }) {
  const t = useT("mail");
  const toast = useToastManager();
  const [busy, startTransition] = useTransition();
  const [editing, setEditing] = useState(levels[0] ? { ...levels[0], rules: levels[0].rules ?? [] } : { name: "", color: "indigo", rules: [{ field: "from", value: "" }] });

  function save() {
    startTransition(async () => {
      const rules = (editing.rules ?? []).filter((r) => r.value.trim()).map((r) => ({ field: r.field, value: r.value.trim() }));
      const res = await mailSaveLevel({ id: editing.id, name: editing.name, color: editing.color, rules });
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
    if (editing.total > 0 && !window.confirm(t("app.level.delete_hint", { n: editing.total }))) return;
    startTransition(async () => {
      const res = await mailDeleteLevel(editing.id);
      if (res.status !== "ok") {
        toast.add({ title: res.message, type: "danger" });
        return;
      }
      toast.add({ title: t("app.level.removed"), type: "success" });
      setEditing({ name: "", color: "indigo", rules: [{ field: "from", value: "" }] });
      onChanged(editing.id);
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
              onClick={() => setEditing({ ...l, rules: l.rules ?? [] })}
              className={`flex items-center gap-2 rounded-sm px-2 py-1.5 text-left text-sm ${editing.id === l.id ? "bg-brand-subtle font-semibold" : "hover:bg-surface-muted"}`}
            >
              <span className="size-3 shrink-0" style={{ background: LEVEL_COLORS[l.color] ?? LEVEL_COLORS.indigo }} aria-hidden />
              <span className="min-w-0 flex-1 truncate">{l.name}</span>
            </button>
          ))}
          <Button variant="outline" size="sm" className="mt-2" onClick={() => setEditing({ name: "", color: "indigo", rules: [{ field: "from", value: "" }] })}>
            <Plus /> {t("app.level.new")}
          </Button>
        </div>
        <div className="flex flex-col gap-3 text-sm">
          <label className="flex flex-col gap-1.5 font-semibold">
            {t("app.level.name")} *
            <Input value={editing.name} maxLength={60} onChange={(e) => setEditing({ ...editing, name: e.target.value })} placeholder="Buyers" />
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
          <fieldset className="flex flex-col gap-1.5">
            <legend className="mb-1 font-semibold">{t("app.level.rules")}</legend>
            <p className="text-xs text-foreground-muted">{t("app.level.rules_hint")}</p>
            {(editing.rules ?? []).map((r, i) => (
              <div key={i} className="flex items-center gap-2">
                <select
                  aria-label={t("app.level.rule_field")}
                  value={r.field}
                  onChange={(e) => setEditing({ ...editing, rules: editing.rules.map((x, j) => (j === i ? { ...x, field: e.target.value } : x)) })}
                  className="h-9 rounded-md border border-border bg-surface px-2 text-sm"
                >
                  {RULE_FIELDS.map((f) => (
                    <option key={f} value={f}>
                      {t(`app.level.fields.${f}`)}
                    </option>
                  ))}
                </select>
                <Input
                  aria-label={t("app.level.rule_value")}
                  value={r.value}
                  maxLength={200}
                  placeholder={t(`app.level.examples.${r.field}`)}
                  onChange={(e) => setEditing({ ...editing, rules: editing.rules.map((x, j) => (j === i ? { ...x, value: e.target.value } : x)) })}
                />
                <Button variant="ghost" size="sm" aria-label={t("app.level.rule_remove")} onClick={() => setEditing({ ...editing, rules: editing.rules.filter((_, j) => j !== i) })}>
                  <X />
                </Button>
              </div>
            ))}
            <Button variant="outline" size="sm" className="self-start" onClick={() => setEditing({ ...editing, rules: [...(editing.rules ?? []), { field: "from", value: "" }] })}>
              <Plus /> {t("app.level.rule_add")}
            </Button>
          </fieldset>
          {editing.id ? <p className="text-foreground-muted">{t("app.level.count", { n: editing.total ?? 0 })}</p> : null}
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
