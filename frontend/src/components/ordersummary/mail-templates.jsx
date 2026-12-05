"use client";

import { useEffect, useRef, useState, useTransition } from "react";
import { useRouter } from "next/navigation";
import { Eye, Link2, MailCheck, RotateCcw, Save, X } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { quiet } from "@/lib/busy";

/*
 * Order Summary → Mail Schedule → Mail template (user, 2026-12-05): the admin
 * designs the edit mail that goes at the set times with the day's edits —
 * subject, the message on top, what the orders are grouped by (Department),
 * each order's heading, a sentence for each column ("PO {after}"), what shows
 * under each order, colour, signature and which columns' edits go — beside a
 * live preview drawn by the server on the latest edits, and may send themself
 * a test. Every order, group and the whole mail link to the sheet filtered to
 * just those orders.
 */

function Chips({ keys, label, onRemove, pick, options, placeholder }) {
  return (
    <div className="mt-2 flex flex-wrap items-center gap-2">
      {keys.map((k) => (
        <span key={k} className="flex items-center gap-1 rounded-md border border-border bg-brand-subtle px-2 py-1 font-medium">
          {label(k)}
          <button type="button" onClick={() => onRemove(k)} aria-label="Remove" className="text-foreground-subtle hover:text-danger"><X className="size-3.5" /></button>
        </span>
      ))}
      <select className="h-8 max-w-56 rounded-md border border-border bg-surface px-2" value="" onChange={(e) => e.target.value && pick(e.target.value)} aria-label={placeholder}>
        <option value="">{placeholder}</option>
        {options.filter((c) => !keys.includes(c.value)).map((c) => <option key={c.value} value={c.value}>{c.label}</option>)}
      </select>
    </div>
  );
}

/** A sentence per column: the column, what the mail says, remove. */
function Phrases({ phrases, columns, onChange, t }) {
  const label = (k) => columns.find((c) => c.value === k)?.label ?? k;
  const keys = Object.keys(phrases);
  return (
    <div className="mt-2 flex flex-col gap-2">
      {keys.map((k) => (
        <div key={k} className="grid grid-cols-[minmax(8rem,12rem)_1fr_auto] items-center gap-2">
          <span className="truncate rounded-md border border-border bg-brand-subtle px-2 py-1.5 font-medium" title={label(k)}>{label(k)}</span>
          <Input value={phrases[k]} maxLength={300} placeholder={t("mailtpl.phrase_hint")} aria-label={label(k)}
            onChange={(e) => onChange({ ...phrases, [k]: e.target.value })} />
          <button type="button" aria-label="Remove" className="text-foreground-subtle hover:text-danger"
            onClick={() => onChange(Object.fromEntries(Object.entries(phrases).filter(([x]) => x !== k)))}><X className="size-4" /></button>
        </div>
      ))}
      <select className="h-8 max-w-72 rounded-md border border-border bg-surface px-2" value="" aria-label={t("mailtpl.phrase_add")}
        onChange={(e) => e.target.value && onChange({ ...phrases, [e.target.value]: "" })}>
        <option value="">{t("mailtpl.phrase_add")}</option>
        {columns.filter((c) => !keys.includes(c.value)).map((c) => <option key={c.value} value={c.value}>{c.label}</option>)}
      </select>
    </div>
  );
}

function MailTemplates({ data, act, base }) {
  const t = useT("ordersummary");
  const router = useRouter();
  const toast = useToastManager();
  const [tpl, setTpl] = useState(data.template);
  const [preview, setPreview] = useState(null);
  const [pending, start] = useTransition();
  const set = (patch) => setTpl((a) => ({ ...a, ...patch }));
  const labelOf = (list) => (key) => list.find((c) => c.value === key)?.label ?? key;
  const headingLabel = labelOf(data.heading_columns ?? []);
  const columnLabel = labelOf(data.columns ?? []);
  const seq = useRef(0);

  // The preview follows the form, a moment after the last change.
  useEffect(() => {
    const n = ++seq.current;
    const id = setTimeout(async () => {
      const res = await quiet(() => act("previewMail", { template: tpl }));
      if (n === seq.current && res?.status === "success") setPreview(res.data);
    }, 500);
    return () => clearTimeout(id);
  }, [tpl, act]);

  const run = (promise, ok) =>
    start(async () => {
      const res = await promise;
      if (res?.status === "success") {
        toast.add({ title: ok(res.data), type: "success" });
        router.refresh();
      } else {
        const first = res?.errors ? Object.values(res.errors)[0]?.[0] : null;
        toast.add({ title: first ?? res?.message ?? t("sheet.error"), type: "danger" });
      }
    });

  const show = data.show ?? ["by", "at"];
  return (
    <section className="rounded-lg border border-border bg-surface p-5">
      <div className="font-semibold">{t("mailtpl.title")}</div>
      <p className="mt-1 text-foreground-muted">{t("mailtpl.explain")}</p>
      <p className="mt-2 flex items-center gap-2 rounded-md bg-brand-subtle px-3 py-2 text-[12px]"><Link2 className="size-4 shrink-0 text-brand" /> {t("mailtpl.links")}</p>

      <div className="mt-4 grid gap-5 xl:grid-cols-2">
        <div className="flex flex-col gap-4">
          <label className="flex flex-col gap-1 font-semibold">
            {t("mailtpl.subject")}
            <Input value={tpl.subject} maxLength={200} onChange={(e) => set({ subject: e.target.value })} />
          </label>
          <label className="flex flex-col gap-1 font-semibold">
            {t("mailtpl.intro")}
            <Textarea rows={3} value={tpl.intro} maxLength={2000} onChange={(e) => set({ intro: e.target.value })} />
          </label>
          <div className="text-[12px] text-foreground-muted">
            <span className="font-semibold">{t("mailtpl.placeholders")}: </span>
            {(data.placeholders ?? []).map((p) => (
              <span key={p} className="mr-3 inline-block"><code className="rounded bg-surface-muted px-1 text-foreground">{`{${p}}`}</code> {t(`mailtpl.ph.${p}`)}</span>
            ))}
          </div>

          <label className="flex max-w-sm flex-col gap-1 font-semibold">
            {t("mailtpl.group_by")}
            <select className="h-9 rounded-md border border-border bg-surface px-2 font-normal" value={tpl.group_by} onChange={(e) => set({ group_by: e.target.value })}>
              <option value="">{t("mailtpl.group_none")}</option>
              {(data.group_columns ?? []).map((c) => <option key={c.value} value={c.value}>{c.label}</option>)}
            </select>
          </label>

          <div>
            <div className="font-semibold">{t("mailtpl.heading")}</div>
            <Chips keys={tpl.heading} label={headingLabel} options={data.heading_columns ?? []} placeholder={t("mailtpl.add")}
              onRemove={(k) => set({ heading: tpl.heading.filter((x) => x !== k) })} pick={(k) => set({ heading: [...tpl.heading, k] })} />
          </div>

          <div>
            <div className="font-semibold">{t("mailtpl.phrases")}</div>
            <p className="mt-1 text-[12px] text-foreground-muted">{t("mailtpl.phrases_explain")}</p>
            <Phrases phrases={tpl.phrases ?? {}} columns={data.columns ?? []} onChange={(phrases) => set({ phrases })} t={t} />
          </div>

          <div>
            <div className="font-semibold">{t("mailtpl.show")}</div>
            <div className="mt-2 flex flex-wrap gap-4">
              {show.map((p) => (
                <label key={p} className="flex items-center gap-2">
                  <Checkbox checked={tpl.show.includes(p)} onCheckedChange={(on) => set({ show: show.filter((x) => (x === p ? on : tpl.show.includes(x))) })} />
                  {t(`mailtpl.show_${p}`)}
                </label>
              ))}
            </div>
          </div>

          <div>
            <div className="font-semibold">{t("mailtpl.columns")}</div>
            {tpl.columns.length === 0 ? <div className="mt-1 text-foreground-muted">{t("mailtpl.columns_all")}</div> : null}
            <Chips keys={tpl.columns} label={columnLabel} options={data.columns ?? []} placeholder={t("mailtpl.add")}
              onRemove={(k) => set({ columns: tpl.columns.filter((x) => x !== k) })} pick={(k) => set({ columns: [...tpl.columns, k] })} />
          </div>

          <div className="flex flex-wrap items-end gap-4">
            <label className="flex flex-col gap-1 font-semibold">
              {t("mailtpl.color")}
              <input type="color" value={tpl.color} onChange={(e) => set({ color: e.target.value })} className="h-9 w-16 cursor-pointer rounded-md border border-border bg-surface p-1" />
            </label>
            <label className="flex min-w-60 flex-1 flex-col gap-1 font-semibold">
              {t("mailtpl.signature")}
              <Textarea rows={2} value={tpl.signature} maxLength={1000} onChange={(e) => set({ signature: e.target.value })} />
            </label>
          </div>

          <div className="flex flex-wrap gap-2">
            <Button disabled={pending} onClick={() => run(act("saveMail", { ...base, template: tpl }), () => t("mailset.saved"))}><Save /> {t("mailtpl.save")}</Button>
            <Button variant="outline" disabled={pending} onClick={() => run(act("testMail", { template: tpl, mail_service_id: base.mail_service_id }), (d) => t("mailtpl.test_sent", { email: d.email }))}><MailCheck /> {t("mailtpl.test")}</Button>
            <Button variant="ghost" disabled={pending} onClick={() => setTpl(data.defaults)}><RotateCcw /> {t("mailtpl.reset")}</Button>
          </div>
        </div>

        <div className="flex min-w-0 flex-col gap-2">
          <div className="flex items-center gap-2 font-semibold"><Eye className="size-4" /> {t("mailtpl.preview")}</div>
          <div className="rounded-md border border-border bg-surface-muted px-3 py-2 text-[12px]">
            <span className="text-foreground-muted">{t("mailtpl.subject_line")} </span>
            <span className="font-semibold">{preview?.subject ?? "…"}</span>
          </div>
          <iframe title={t("mailtpl.preview")} sandbox="" srcDoc={preview?.html ?? ""} className="h-[640px] w-full rounded-md border border-border bg-white" />
        </div>
      </div>
    </section>
  );
}

export { MailTemplates };
