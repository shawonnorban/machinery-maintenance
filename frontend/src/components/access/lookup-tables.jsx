"use client";

import { useMemo, useRef, useState, useTransition } from "react";
import { Check, Download, ListChecks, Pencil, Plus, RotateCcw, Search, Trash2, X } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { Input } from "@/components/ui/input";
import { Modal } from "@/components/ui/modal";
import { Switch } from "@/components/ui/switch";
import { Textarea } from "@/components/ui/textarea";
import { useToastManager } from "@/components/ui/toast";
import { cn } from "@/lib/utils";
import { useT } from "@/lib/i18n";

/*
 * Lookup Table Master (AnnotechERP 02/01; one page since 2026-12-20, user:
 * "design পরিবর্তন কর"): the lists on the left, searched and grouped by the
 * module their name starts with ("Order Summary – AOP"); the open list's values
 * on the right, added, changed, switched off and deleted in place. Picking a
 * list does not leave the page; the address keeps ?table=<code>.
 *
 * A starting (shared) list is never changed itself: its first change or delete
 * makes the company's copy, marked "Company copy", and Back to starting list
 * deletes that copy.
 */

const SPLIT = " – ";
const groupOf = (table) => (table.name.includes(SPLIT) ? table.name.split(SPLIT)[0] : "");
const shortName = (table) => (table.name.includes(SPLIT) ? table.name.split(SPLIT).slice(1).join(SPLIT) : table.name);
const has = (needle, ...texts) => !needle || texts.some((x) => String(x ?? "").toLowerCase().includes(needle));
const tidy = (text) => text.trim().toLowerCase();

/** A code made from the value's name ("Garments Wash" → GARMENTS_WASH), free in this list. */
function codeFor(name, values) {
  const base = name.toUpperCase().replace(/[^A-Z0-9]+/g, "_").replace(/^_+|_+$/g, "").slice(0, 40) || "VALUE";
  const taken = new Set(values.map((v) => v.code));
  let code = base;
  for (let i = 2; taken.has(code); i += 1) code = `${base}_${i}`;
  return code;
}

function exportCsv(name, head, rows) {
  const escape = (text) => `"${String(text ?? "").replaceAll('"', '""')}"`;
  const blob = new Blob([`\uFEFF${[head, ...rows].map((r) => r.map(escape).join(",")).join("\n")}`], { type: "text/csv;charset=utf-8" });
  const link = document.createElement("a");
  link.href = URL.createObjectURL(blob);
  link.download = `${name}.csv`;
  link.click();
  URL.revokeObjectURL(link.href);
}

function SearchBox({ value, onChange, label, className }) {
  return (
    <div className={cn("relative", className)}>
      <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-foreground-subtle" />
      <Input value={value} onChange={(e) => onChange(e.target.value)} placeholder={label} aria-label={label} className="pl-8" />
    </div>
  );
}

function RowButton({ label, className, children, ...props }) {
  return (
    <button type="button" aria-label={label} title={label} className={cn("inline-flex size-8 items-center justify-center rounded-sm text-foreground-muted hover:bg-surface-muted hover:text-foreground disabled:opacity-50 [&_svg]:size-4", className)} {...props}>
      {children}
    </button>
  );
}

function LookupTables({ initial, actions }) {
  const t = useT("access");
  const tc = useT("common");
  const toast = useToastManager();
  const [state, setState] = useState(initial);
  const [pending, start] = useTransition();
  const [find, setFind] = useState("");
  const [only, setOnly] = useState("all");
  const [editing, setEditing] = useState(null); // the list's own dialog: "new" or the list
  const [deleting, setDeleting] = useState(null); // {value} or {table}

  const { tables, values } = state;
  const table = tables.find((x) => x.code === state.code) ?? null;

  const run = (work, done, after) =>
    start(async () => {
      const res = await work();
      if (res?.status !== "success") {
        toast.add({ title: res?.message ?? t("lk.failed"), type: "danger" });
        return;
      }
      setState((now) => ({ tables: res.tables ?? now.tables, code: res.code, values: res.values }));
      const url = new URL(window.location.href);
      url.searchParams.delete("tab");
      if (res.code) url.searchParams.set("table", res.code);
      window.history.replaceState(window.history.state, "", url);
      if (done) toast.add({ title: done, type: "success" });
      after?.();
    });

  // The left side: the lists under the module they belong to, the general ones first.
  const groups = useMemo(() => {
    const needle = tidy(find);
    const out = new Map();
    for (const x of tables) {
      if (only === "own" && x.is_system) continue;
      if (!has(needle, x.name, x.code, x.description)) continue;
      const g = groupOf(x);
      out.set(g, [...(out.get(g) ?? []), x]);
    }
    return [...out.entries()].sort(([a], [b]) => (a === "" ? -1 : b === "" ? 1 : a.localeCompare(b)));
  }, [tables, find, only]);
  const ownCount = tables.filter((x) => !x.is_system).length;

  return (
    <div className="grid grid-cols-1 items-start gap-4 lg:grid-cols-[300px_minmax(0,1fr)] xl:grid-cols-[340px_minmax(0,1fr)]">
      <section aria-label={t("lk.lists")} className="flex max-h-[420px] flex-col rounded-md border border-border bg-surface lg:sticky lg:top-20 lg:max-h-[calc(100dvh-15.5rem)]">
        <div className="flex flex-col gap-2.5 border-b border-border p-3">
          <div className="flex items-center justify-between gap-2">
            <h2 className="text-sm font-semibold text-foreground">{t("lk.lists")}</h2>
            <span className="flex gap-1">
              <RowButton label={t("lk.export_lists")} onClick={() => exportCsv("lookup-tables", [t("lookup_fields.code"), t("lookup_fields.name"), t("lookup_fields.values_count"), t("lookup_fields.description")], tables.map((x) => [x.code, x.name, x.values_count, x.description]))}>
                <Download />
              </RowButton>
              <Button size="sm" onClick={() => setEditing("new")}>
                <Plus /> {t("lk.new_list")}
              </Button>
            </span>
          </div>
          <SearchBox value={find} onChange={setFind} label={t("lk.find_list")} />
          <div className="flex gap-1.5">
            {[["all", t("lk.all"), tables.length], ["own", t("lk.own"), ownCount]].map(([key, label, n]) => (
              <button key={key} type="button" onClick={() => setOnly(key)} aria-pressed={only === key} className={cn("rounded-full border px-2.5 py-1 text-xs font-medium", only === key ? "border-brand bg-brand text-brand-foreground" : "border-border text-foreground-muted hover:border-brand hover:text-foreground")}>
                {label} <span className="tabular-nums">{n}</span>
              </button>
            ))}
          </div>
        </div>
        <div className="min-h-0 flex-1 overflow-y-auto pb-1.5">
          {groups.length === 0 ? <p className="px-4 py-8 text-center text-sm text-foreground-muted">{t("lk.no_list")}</p> : null}
          {groups.map(([group, list]) => (
            <div key={group || "general"}>
              <h3 className="sticky top-0 z-10 flex justify-between bg-surface px-4 pt-3 pb-1.5 text-xs font-semibold text-foreground-muted">
                {group || t("lk.general")} <span className="font-normal tabular-nums">{list.length}</span>
              </h3>
              <ul className="px-1.5">
                {list.map((x) => {
                  const on = x.code === state.code;
                  return (
                    <li key={x.code}>
                      <button type="button" onClick={() => !on && run(() => actions.open(x.id))} aria-current={on ? "true" : undefined} title={x.code} className={cn("flex w-full items-center gap-2 rounded-sm px-2.5 py-2 text-left text-sm", on ? "bg-brand-subtle font-semibold text-brand-hover" : "text-foreground hover:bg-surface-muted", !x.active && "text-foreground-subtle")}>
                        <span className="min-w-0 flex-1 truncate">{shortName(x)}</span>
                        {x.is_system ? null : <span className="size-1.5 shrink-0 rounded-full bg-info" title={x.customised ? t("company_copy") : t("lk.own_list")} />}
                        <span className="shrink-0 text-xs font-normal text-foreground-muted tabular-nums">{x.values_count}</span>
                      </button>
                    </li>
                  );
                })}
              </ul>
            </div>
          ))}
        </div>
      </section>

      {table ? (
        // Its search, its half-typed value and its open row belong to one list: another list starts clean.
        <Values key={table.code} table={table} values={values} pending={pending} run={run} actions={actions} t={t} tc={tc} onEditTable={() => setEditing(table)} onDelete={setDeleting} />
      ) : (
        <div className="rounded-md border border-border bg-surface py-16 text-center text-sm text-foreground-muted">{t("choose_lookup")}</div>
      )}

      {editing ? (
        <TableDialog
          table={editing === "new" ? null : editing}
          tables={tables}
          pending={pending}
          t={t}
          onClose={() => setEditing(null)}
          onSave={(body) => run(() => actions.saveTable(state.code, editing === "new" ? null : editing.id, body), editing === "new" ? t("lk.list_added") : t("lk.saved"), () => {
            // A new list is seen on the left, whatever was searched there.
            if (editing === "new") setFind("");
            setEditing(null);
          })}
        />
      ) : null}

      <ConfirmDialog
        open={Boolean(deleting)}
        onOpenChange={() => setDeleting(null)}
        title={deleting?.value ? t("lk.delete_value", { name: deleting.value.name }) : deleting?.table?.customised ? t("lk.back_title", { name: deleting.table.name }) : t("lk.delete_list", { name: deleting?.table?.name ?? "" })}
        description={deleting?.value ? (table?.is_system && deleting.value.is_system ? t("lk.delete_value_shared") : t("lk.delete_value_text")) : deleting?.table?.customised ? t("lk.back_text") : t("lk.delete_list_text")}
        confirmLabel={deleting?.table?.customised ? t("lk.back") : tc("delete")}
        cancelLabel={t("lk.cancel")}
        loading={pending}
        onConfirm={() => (deleting.value ? run(() => actions.deleteValue(table.code, table.id, deleting.value.id), t("lk.deleted"), () => setDeleting(null)) : run(() => actions.deleteTable(deleting.table.code, deleting.table.id), deleting.table.customised ? t("lk.back_done") : t("lk.deleted"), () => setDeleting(null)))}
      />
    </div>
  );
}

const blank = { name: "", name_bn: "" };

function Values({ table, values, pending, run, actions, t, tc, onEditTable, onDelete }) {
  const [find, setFind] = useState("");
  const [add, setAdd] = useState(blank);
  const [row, setRow] = useState(null); // the row being changed, as typed
  const addBox = useRef(null);

  const needle = tidy(find);
  const shown = values.filter((v) => has(needle, v.name, v.name_bn, v.code));
  const off = values.filter((v) => !v.active).length;
  const twin = add.name.trim() ? values.find((v) => tidy(v.name) === tidy(add.name)) : null;
  const rowTwin = row ? values.find((v) => v.id !== row.id && tidy(v.name) === tidy(row.name)) : null;

  const addValue = (e) => {
    e.preventDefault();
    if (!add.name.trim() || twin || pending) return;
    const last = values.reduce((n, v) => Math.max(n, v.sort_order ?? 0), 0);
    run(
      () => actions.saveValue(table.code, table.id, null, { code: codeFor(add.name, values), name: add.name.trim(), name_bn: add.name_bn.trim() || null, sort_order: Math.min(last + 10, 100000), active: true }),
      t("lk.value_added", { name: add.name.trim() }),
      () => {
        setAdd(blank);
        addBox.current?.focus();
      },
    );
  };
  // The whole row each time: the API reads a missing order as 0.
  const saveRow = (v, done, after) => run(() => actions.saveValue(table.code, table.id, v.id, { name: v.name.trim(), name_bn: (v.name_bn ?? "").trim() || null, sort_order: Number(v.sort_order) || 0, active: v.active }), done, after);
  const keepRow = () => {
    if (!row.name.trim() || rowTwin || pending) return;
    saveRow(row, t("lk.saved"), () => setRow(null));
  };
  const rowKeys = (e) => {
    if (e.key === "Enter") {
      e.preventDefault();
      keepRow();
    } else if (e.key === "Escape") setRow(null);
  };

  return (
    <section aria-label={table.name} aria-busy={pending} className="min-w-0 rounded-md border border-border bg-surface">
      <div className="flex flex-wrap items-start justify-between gap-3 px-5 pt-4 pb-3">
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <h2 className="text-lg font-semibold text-foreground">{table.name}</h2>
            {table.is_system ? <Badge>{t("lk.starting_list")}</Badge> : <Badge variant="info">{table.customised ? t("company_copy") : t("lk.own_list")}</Badge>}
            {table.active ? null : <Badge variant="warning">{t("lk.off")}</Badge>}
          </div>
          <p className="mt-1 text-sm text-foreground-muted">
            {table.description ? <>{table.description} </> : null}
            <span className="font-mono text-xs">{table.code}</span>
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Button size="sm" variant="outline" disabled={!values.length} onClick={() => exportCsv(table.code, [t("value_fields.code"), t("value_fields.name"), t("value_fields.name_bn"), t("value_fields.sort_order"), t("value_fields.active")], values.map((v) => [v.code, v.name, v.name_bn, v.sort_order, v.active ? t("lk.on") : t("lk.off")]))}>
            <Download /> {t("lk.export")}
          </Button>
          {table.is_system ? null : (
            <>
              <Button size="sm" variant="outline" onClick={onEditTable}>
                <Pencil /> {t("lk.edit_list")}
              </Button>
              <Button size="sm" variant="outline" className="text-danger" onClick={() => onDelete({ table })}>
                {table.customised ? <RotateCcw /> : <Trash2 />} {table.customised ? t("lk.back") : t("lk.delete_this")}
              </Button>
            </>
          )}
        </div>
      </div>

      <form onSubmit={addValue} className="border-y border-border bg-surface-muted/60 px-5 py-3">
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]">
          <Input ref={addBox} value={add.name} maxLength={255} onChange={(e) => setAdd({ ...add, name: e.target.value })} placeholder={t("lk.new_value")} aria-label={t("lk.new_value")} aria-invalid={twin ? true : undefined} />
          <Input value={add.name_bn} maxLength={255} onChange={(e) => setAdd({ ...add, name_bn: e.target.value })} placeholder={t("lk.new_value_bn")} aria-label={t("lk.new_value_bn")} />
          <Button type="submit" className="h-9" disabled={!add.name.trim() || Boolean(twin) || pending}>
            <Plus /> {t("lk.add")}
          </Button>
        </div>
        {twin ? <p className="mt-1.5 text-xs text-danger">{t("lk.twin", { name: twin.name })}</p> : null}
        {table.is_system ? <p className="mt-1.5 text-xs text-foreground-muted">{t("lk.shared_hint")}</p> : null}
      </form>

      <div className="flex flex-wrap items-center justify-between gap-3 px-5 py-3">
        <SearchBox value={find} onChange={setFind} label={t("lk.find_value")} className="w-full sm:w-72" />
        <span className="text-xs text-foreground-muted">{needle ? t("lk.shown", { n: shown.length, total: values.length }) : off ? t("lk.count_off", { n: values.length, off }) : t("lk.count", { n: values.length })}</span>
      </div>

      {/* relative: the switches' hidden inputs stay in this box instead of widening a phone's page. There the order and code are left out. */}
      <div className="relative overflow-x-auto">
        <table className="w-full text-sm sm:min-w-[560px]">
          <thead>
            <tr className="border-y border-border bg-surface-muted text-left text-xs text-foreground-muted">
              <th className="hidden w-20 px-5 py-2 font-semibold sm:table-cell">{t("value_fields.sort_order")}</th>
              <th className="py-2 pr-2 pl-5 font-semibold sm:pl-2">{t("value_fields.name")}</th>
              <th className="px-2 py-2 font-semibold">{t("value_fields.name_bn")}</th>
              <th className="hidden px-2 py-2 font-semibold sm:table-cell">{t("value_fields.code")}</th>
              <th className="w-16 px-2 py-2 font-semibold">{t("lk.on")}</th>
              <th className="w-24 px-5 py-2"><span className="sr-only">{t("action")}</span></th>
            </tr>
          </thead>
          <tbody>
            {shown.length === 0 ? (
              <tr>
                <td colSpan={6} className="px-5 py-12 text-center text-foreground-muted">
                  <ListChecks className="mx-auto mb-2 size-6 text-foreground-subtle" />
                  {needle ? t("lk.no_value") : t("lk.empty")}
                </td>
              </tr>
            ) : null}
            {shown.map((v) =>
              row?.id === v.id ? (
                <tr key={v.id} className="border-b border-border bg-brand-subtle/50 last:border-0" onKeyDown={rowKeys}>
                  <td className="hidden py-2 pr-2 pl-5 align-top sm:table-cell"><Input type="number" min={0} max={100000} value={row.sort_order} onChange={(e) => setRow({ ...row, sort_order: e.target.value })} aria-label={t("value_fields.sort_order")} className="px-2" /></td>
                  <td className="py-2 pr-2 pl-5 align-top sm:pl-2">
                    <Input autoFocus value={row.name} maxLength={255} onChange={(e) => setRow({ ...row, name: e.target.value })} aria-label={t("value_fields.name")} aria-invalid={rowTwin || !row.name.trim() ? true : undefined} />
                    {rowTwin ? <p className="mt-1 text-xs text-danger">{t("lk.twin", { name: rowTwin.name })}</p> : null}
                  </td>
                  <td className="px-2 py-2 align-top"><Input value={row.name_bn ?? ""} maxLength={255} onChange={(e) => setRow({ ...row, name_bn: e.target.value })} aria-label={t("value_fields.name_bn")} /></td>
                  <td className="hidden px-2 py-2 font-mono text-xs text-foreground-muted sm:table-cell">{v.code}</td>
                  <td className="px-2 py-2"><Switch checked={row.active} onCheckedChange={(on) => setRow({ ...row, active: on })} aria-label={t("lk.on")} /></td>
                  <td className="py-2 pr-5 text-right whitespace-nowrap">
                    <RowButton label={t("save")} disabled={pending || !row.name.trim() || Boolean(rowTwin)} className="text-success" onClick={keepRow}><Check /></RowButton>
                    <RowButton label={t("lk.cancel")} onClick={() => setRow(null)}><X /></RowButton>
                  </td>
                </tr>
              ) : (
                <tr key={v.id} className={cn("border-b border-border last:border-0 hover:bg-surface-muted/50", !v.active && "text-foreground-subtle")}>
                  <td className="hidden py-1.5 pr-2 pl-5 text-foreground-muted tabular-nums sm:table-cell">{v.sort_order}</td>
                  <td className="py-1.5 pr-2 pl-5 font-medium sm:pl-2" onDoubleClick={() => setRow({ ...v })}>{v.name}</td>
                  <td className="px-2 py-1.5">{v.name_bn || <span className="text-foreground-subtle">—</span>}</td>
                  <td className="hidden px-2 py-1.5 font-mono text-xs text-foreground-muted sm:table-cell">{v.code}</td>
                  <td className="px-2 py-1.5"><Switch checked={v.active} disabled={pending} onCheckedChange={(on) => saveRow({ ...v, active: on }, on ? t("lk.turned_on", { name: v.name }) : t("lk.turned_off", { name: v.name }))} aria-label={`${v.name} — ${t("lk.on")}`} /></td>
                  <td className="py-1.5 pr-5 text-right whitespace-nowrap">
                    <RowButton label={`${t("lk.edit")} ${v.name}`} onClick={() => setRow({ ...v })}><Pencil /></RowButton>
                    <RowButton label={`${tc("delete")} ${v.name}`} className="hover:bg-danger-subtle hover:text-danger" onClick={() => onDelete({ value: v })}><Trash2 /></RowButton>
                  </td>
                </tr>
              ),
            )}
          </tbody>
        </table>
      </div>
    </section>
  );
}

/** A list's own name, code, note and status. The code is typed once, when the list is made. */
function TableDialog({ table, tables, pending, t, onClose, onSave }) {
  const [form, setForm] = useState({ name: table?.name ?? "", code: table?.code ?? "", description: table?.description ?? "", active: table?.active ?? true });
  const [typedCode, setTypedCode] = useState(false);
  const code = table ? table.code : typedCode ? form.code : form.name.trim() ? codeFor(form.name, tables) : "";
  const save = (e) => {
    e.preventDefault();
    if (!form.name.trim() || !code) return;
    onSave({ ...(table ? {} : { code }), name: form.name.trim(), description: form.description.trim() || null, active: form.active });
  };

  return (
    <Modal open onOpenChange={(open) => !open && onClose()} title={table ? t("lk.edit_list") : t("lk.new_list")} description={table ? undefined : t("lk.new_list_hint")}>
      <form onSubmit={save} className="flex flex-col gap-4">
        <label className="flex flex-col gap-1.5 text-sm font-medium">
          {t("lookup_fields.name")}
          <Input autoFocus required maxLength={255} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder="Shipment Mode" />
        </label>
        <label className="flex flex-col gap-1.5 text-sm font-medium">
          {t("lookup_fields.code")}
          <Input
            required
            maxLength={48}
            disabled={Boolean(table)}
            value={code}
            onChange={(e) => {
              setTypedCode(true);
              setForm({ ...form, code: e.target.value.toUpperCase().replace(/[^A-Z0-9_-]/g, "_") });
            }}
            className="font-mono"
          />
          <span className="text-xs font-normal text-foreground-muted">{t("lk.code_help")}</span>
        </label>
        <label className="flex flex-col gap-1.5 text-sm font-medium">
          {t("lookup_fields.description")}
          <Textarea rows={2} maxLength={2000} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} />
        </label>
        <label className="flex items-center gap-2 text-sm">
          <Checkbox checked={form.active} onCheckedChange={(on) => setForm({ ...form, active: Boolean(on) })} /> {t("lk.list_on")}
        </label>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose} disabled={pending}>{t("lk.cancel")}</Button>
          <Button type="submit" loading={pending} disabled={!form.name.trim() || !code}>{t("save")}</Button>
        </div>
      </form>
    </Modal>
  );
}

export { LookupTables };
