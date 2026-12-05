"use client";

import { useMemo, useState, useTransition } from "react";
import { useRouter } from "next/navigation";
import { ChevronDown, ChevronRight, Plus, Save, ShieldCheck, Trash2, Users } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";

/*
 * Setup → Column Access (user, 2026-12-05), for Order Summary and Dev Sample
 * Status alike: profiles of hidden / view-only / editable groups and columns.
 * A group's level is what its columns take unless one is set on its own; what
 * nothing names stays editable. A formula reading a hidden column is hidden
 * too, and a worked-out column is at most view-only — both shown here. The
 * profiles are given to people in Merchandising Team.
 */

const LEVELS = ["none", "view", "edit"];
const TONE = { none: "bg-danger text-white border-danger", view: "bg-warning text-white border-warning", edit: "bg-success text-white border-success" };

function Levels({ value, onChange, inherit, t, small }) {
  const opts = inherit ? ["", ...LEVELS] : LEVELS;
  return (
    <div className="inline-flex overflow-hidden rounded-md border border-border">
      {opts.map((l) => (
        <button key={l || "inherit"} type="button" onClick={() => onChange(l)}
          className={`border-l border-border px-2 ${small ? "py-0.5 text-[11px]" : "py-1 text-[12px]"} font-semibold first:border-l-0 ${value === l ? (l ? TONE[l] : "bg-surface-muted text-foreground") : "bg-surface text-foreground-muted hover:bg-surface-muted"}`}>
          {t(`cprof.level.${l || "inherit"}`)}
        </button>
      ))}
    </div>
  );
}

function ColumnAccess({ data, act }) {
  const t = useT("ordersummary");
  const router = useRouter();
  const toast = useToastManager();
  const [pending, start] = useTransition();
  const blank = { id: null, name: "", grants: { groups: {}, columns: {} }, users: [] };
  const [pick, setPick] = useState(data.profiles[0]?.id ?? null);
  const current = data.profiles.find((p) => p.id === pick) ?? null;
  const [form, setForm] = useState(() => (current ? structuredClone(current) : structuredClone(blank)));
  const [deleting, setDeleting] = useState(null);

  const open = (p) => {
    setPick(p?.id ?? null);
    setForm(structuredClone(p ?? blank));
  };

  const groupOf = useMemo(() => Object.fromEntries(data.groups.flatMap((g) => g.columns.map((c) => [c.key, g.code]))), [data.groups]);
  const worked = useMemo(() => Object.fromEntries(data.groups.flatMap((g) => g.columns.map((c) => [c.key, c]))), [data.groups]);

  // Each column's level as the server works it out: own, else its group's, else edit; a formula over a hidden column hidden.
  const levels = useMemo(() => {
    const out = {};
    for (const g of data.groups) for (const c of g.columns) out[c.key] = form.grants.columns[c.key] || form.grants.groups[g.code] || "edit";
    for (let round = 0; round < 6; round++) {
      for (const c of Object.values(worked)) if (out[c.key] !== "none" && (c.reads ?? []).some((r) => out[r] === "none")) out[c.key] = "none";
    }
    for (const c of Object.values(worked)) if (c.worked && out[c.key] === "edit") out[c.key] = "view";
    return out;
  }, [form.grants, data.groups, worked]);

  const setGroup = (code, level) => setForm((f) => ({ ...f, grants: { ...f.grants, groups: { ...f.grants.groups, [code]: level } } }));
  const setColumn = (key, level) => setForm((f) => {
    const columns = { ...f.grants.columns };
    if (level) columns[key] = level; else delete columns[key];
    return { ...f, grants: { ...f.grants, columns } };
  });

  const run = (promise, ok, after) =>
    start(async () => {
      const res = await promise;
      if (res?.status === "success") {
        toast.add({ title: ok, type: "success" });
        after?.(res.data);
        router.refresh();
      } else {
        const first = res?.errors ? Object.values(res.errors)[0]?.[0] : null;
        toast.add({ title: first ?? res?.message ?? t("sheet.error"), type: "danger" });
      }
    });

  const counts = LEVELS.reduce((o, l) => ({ ...o, [l]: Object.values(levels).filter((x) => x === l).length }), {});

  return (
    <div className="grid gap-4 text-[13px] lg:grid-cols-[16rem_1fr]">
      <aside className="flex flex-col gap-2">
        <Button onClick={() => open(null)}><Plus /> {t("cprof.add")}</Button>
        {data.profiles.length === 0 ? <p className="text-foreground-muted">{t("cprof.none")}</p> : null}
        {data.profiles.map((p) => (
          <button key={p.id} type="button" onClick={() => open(p)}
            className={`rounded-lg border px-3 py-2 text-left ${pick === p.id ? "border-brand bg-brand-subtle" : "border-border bg-surface hover:bg-surface-muted"}`}>
            <div className="flex items-center gap-2 font-semibold"><ShieldCheck className="size-4 text-brand" /> {p.name}</div>
            <div className="mt-0.5 flex items-center gap-1 text-[12px] text-foreground-muted"><Users className="size-3.5" /> {t("cprof.holders", { n: p.users.length })}</div>
          </button>
        ))}
        <p className="mt-2 text-[12px] text-foreground-muted">{t("cprof.explain")}</p>
      </aside>

      <section className="rounded-lg border border-border bg-surface p-5">
        <div className="flex flex-wrap items-end gap-3">
          <label className="flex min-w-64 flex-1 flex-col gap-1 font-semibold">
            {t("cprof.name")}
            <Input value={form.name} maxLength={80} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} placeholder={t("cprof.name_hint")} />
          </label>
          <Button disabled={pending || !form.name.trim()} onClick={() => run(act("saveProfile", { sheet: data.sheet, name: form.name, grants: form.grants }, form.id), t("cprof.saved"), (d) => { const id = d?.id ?? form.id; setPick(id); setForm((f) => ({ ...f, id })); })}><Save /> {t("sheet.save")}</Button>
          {form.id ? <Button variant="outline" disabled={pending} onClick={() => setDeleting(form)}><Trash2 /> {t("cprof.delete")}</Button> : null}
        </div>

        <div className="mt-3 flex flex-wrap gap-3 text-[12px]">
          {LEVELS.map((l) => <span key={l} className={`rounded-full border px-2 py-0.5 font-semibold ${TONE[l]}`}>{t(`cprof.level.${l}`)}: {counts[l]}</span>)}
          {form.users?.length ? <span className="text-foreground-muted">{t("cprof.held_by")}: {form.users.map((u) => u.name).join(", ")}</span> : <span className="text-foreground-muted">{t("cprof.give_hint")}</span>}
        </div>

        <div className="mt-4 overflow-x-auto">
          <table className="w-full border-collapse text-[12px]">
            <thead>
              <tr className="border-b border-border text-left text-foreground-muted">
                <th className="py-2 pr-3">{t("cprof.column")}</th>
                <th className="py-2 pr-3">{t("cprof.set")}</th>
                <th className="py-2">{t("cprof.result")}</th>
              </tr>
            </thead>
            <tbody>
              {data.groups.map((g) => (
                <GroupRows key={g.code} g={g} t={t} form={form} levels={levels} setGroup={setGroup} setColumn={setColumn} groupOf={groupOf} worked={worked} />
              ))}
            </tbody>
          </table>
        </div>
      </section>

      <ConfirmDialog open={Boolean(deleting)} onOpenChange={(o) => !o && setDeleting(null)} title={t("cprof.delete_title", { name: deleting?.name ?? "" })} description={t("cprof.delete_text")}
        confirmLabel={t("cprof.delete")} cancelLabel={t("sheet.cancel")} destructive loading={pending}
        onConfirm={() => run(act("deleteProfile", deleting.id), t("cprof.deleted"), () => { setDeleting(null); open(null); })} />
    </div>
  );
}

function GroupRows({ g, t, form, levels, setGroup, setColumn, worked }) {
  const gl = form.grants.groups[g.code] || "edit";
  // Folded by default; a group with a column set on its own opens by itself.
  const [open, setOpen] = useState(() => g.columns.some((c) => form.grants.columns[c.key]));
  const counts = g.columns.reduce((o, c) => ({ ...o, [levels[c.key]]: (o[levels[c.key]] ?? 0) + 1 }), {});
  return (
    <>
      <tr className="border-b border-border bg-surface-muted">
        <td className="py-2 pr-3 font-bold">
          <button type="button" onClick={() => setOpen((o) => !o)} className="flex items-center gap-1 text-left">
            {open ? <ChevronDown className="size-4" /> : <ChevronRight className="size-4" />} {g.name}
            <span className="ml-1 font-normal text-foreground-muted">({g.columns.length})</span>
          </button>
        </td>
        <td className="py-2 pr-3"><Levels value={gl} onChange={(l) => setGroup(g.code, l)} t={t} /></td>
        <td className="py-2 text-foreground-muted">
          {LEVELS.filter((l) => counts[l]).map((l) => <span key={l} className={`mr-1 rounded px-1.5 py-0.5 text-[11px] font-semibold ${TONE[l]}`}>{t(`cprof.level.${l}`)} {counts[l]}</span>)}
          <span className="ml-1">{t("cprof.group_hint")}</span>
        </td>
      </tr>
      {open && g.columns.map((c) => {
        const own = form.grants.columns[c.key] || "";
        const res = levels[c.key];
        const why = res === "none" && own !== "none" && (own || gl) !== "none"
          ? t("cprof.why_reads", { columns: (c.reads ?? []).filter((r) => levels[r] === "none").map((r) => worked[r]?.label ?? r).join(", ") })
          : c.worked && (own || gl) === "edit" ? t("cprof.why_worked") : "";
        return (
          <tr key={c.key} className="border-b border-border">
            <td className="py-1.5 pl-4 pr-3">{c.label}</td>
            <td className="py-1.5 pr-3"><Levels value={own} onChange={(l) => setColumn(c.key, l)} inherit t={t} small /></td>
            <td className="py-1.5">
              <span className={`rounded px-1.5 py-0.5 text-[11px] font-semibold ${TONE[res]}`}>{t(`cprof.level.${res}`)}</span>
              {why ? <span className="ml-2 text-foreground-muted">{why}</span> : null}
            </td>
          </tr>
        );
      })}
    </>
  );
}

export { ColumnAccess };
