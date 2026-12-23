"use client";

import { Fragment, useEffect, useMemo, useState, useTransition } from "react";
import { useRouter } from "next/navigation";
import { ChevronDown, ChevronRight, ChevronsDownUp, ChevronsUpDown, Loader2, Plus, Save, Trash2, X } from "lucide-react";
import { cn } from "@/lib/utils";
import { Button } from "@/components/ui/button";
import { useToastManager } from "@/components/ui/toast";
import { UomSelect } from "@/components/erp/uom-select";
import { amount, money, th, td } from "./format";
import { SearchPick } from "./search-pick";

/*
 * Post-Budget → the budget's accessories edited by hand (user, 2026-12-08):
 * the cost sheet import sometimes needs changing. With postbudget.accessories
 * (the Merchandising Head for now) every line of every job can be changed —
 * item and supplier from their masters, the unit from the units master,
 * detail, nominated, rate, cost/dz, the budget USD, remarks — new lines
 * added to any job, and lines deleted. A line issued against cannot go below
 * what is issued, and cannot be deleted. Saved all at once; every change is
 * in the budget's history.
 *
 * 2026-12-23 (user): each job (with its styles) opens and closes on its
 * heading; all open or shut at once; a job's lines deleted together (the
 * ones issued against stay).
 */

const NOMINATED = ["Nominated", "Non Nominated"];
let seq = 0;
const asText = (v) => (v === null || v === undefined ? "" : String(v));

function AccessoriesEditor({ budget, act, t, onClose }) {
  const router = useRouter();
  const toast = useToastManager();
  const [pending, start] = useTransition();
  const [opts, setOpts] = useState(null);
  const jobNos = useMemo(() => budget.jobs.map((j) => j.job_no), [budget.jobs]);
  // A job's styles: its style rows (one job, several styles), else its style.
  const stylesOf = useMemo(
    () => Object.fromEntries(budget.jobs.map((j) => [j.job_no, [...new Set((j.rows?.length ? j.rows.map((r) => r.style) : [j.style]).filter(Boolean))]])),
    [budget.jobs],
  );
  const [shut, setShut] = useState(() => new Set());
  const toggle = (job) =>
    setShut((s0) => {
      const x = new Set(s0);
      x.has(job) ? x.delete(job) : x.add(job);
      return x;
    });
  const [rows, setRows] = useState(() =>
    (budget.accessories ?? []).flatMap((g) =>
      g.lines.map((l) => ({
        key: `a${++seq}`, id: l.id, job_no: g.job_no, item: l.item ?? "", accessory_item_id: l.accessory_item_id ?? null, detail: asText(l.detail),
        supplier_id: l.supplier_id ?? null, supplier: l.supplier ?? "", nominated: l.nominated ?? "", unit: l.unit ?? "", rate: asText(l.rate), cost_dz: asText(l.cost_dz),
        usd: asText(l.usd), issued: Number(l.issued ?? 0), remarks: asText(l.remarks),
      })),
    ),
  );

  useEffect(() => {
    let alive = true;
    act("accessoryOptions").then((res) => alive && setOpts(res?.status === "success" ? res.data : { items: [], suppliers: [] }));
    return () => {
      alive = false;
    };
  }, [act]);

  const itemOptions = useMemo(() => (opts?.items ?? []).map((i) => ({ value: i.id, label: i.name, hint: i.unit ?? "" })), [opts]);
  const supplierOptions = useMemo(() => (opts?.suppliers ?? []).map((s) => ({ value: s.id, label: s.name })), [opts]);
  const set = (key, patch) => setRows((rs) => rs.map((r) => (r.key === key ? { ...r, ...patch } : r)));
  const add = (job) =>
    setRows((rs) => [...rs, { key: `a${++seq}`, id: null, job_no: job, item: "", accessory_item_id: null, detail: "", supplier_id: null, supplier: "", nominated: "", unit: "", rate: "", cost_dz: "", usd: "", issued: 0, remarks: "" }]);
  const remove = (key) => setRows((rs) => rs.filter((r) => r.key !== key));
  const removeJob = (job) => setRows((rs) => rs.filter((r) => r.job_no !== job || r.issued > 0));

  const bad = (r) => !r.item.trim() || amount(r.usd) === null || Number.isNaN(amount(r.usd)) || amount(r.usd) + 0.00005 < r.issued || Number.isNaN(amount(r.rate)) || Number.isNaN(amount(r.cost_dz));
  const anyBad = rows.some(bad);
  const total = rows.reduce((a, r) => a + (amount(r.usd) || 0), 0);
  const before = (budget.accessories ?? []).reduce((a, g) => a + g.lines.reduce((x, l) => x + Number(l.usd ?? 0), 0), 0);

  const save = () =>
    start(async () => {
      const res = await act("saveAccessories", budget.budget_no, {
        version: budget.version,
        lines: rows.map((r) => ({
          id: r.id, job_no: r.job_no, item: r.item.trim(), accessory_item_id: r.accessory_item_id, detail: r.detail.trim() || null, supplier_id: r.supplier_id,
          nominated: r.nominated || null, unit: r.unit || null, rate: amount(r.rate), cost_dz: amount(r.cost_dz), usd: amount(r.usd) ?? 0, remarks: r.remarks.trim() || null,
        })),
      });
      if (res?.status === "success") {
        toast.add({ title: t("acc.saved"), type: "success" });
        onClose();
        router.refresh();
      } else toast.add({ title: Object.values(res?.errors ?? {})[0]?.[0] ?? res?.message ?? t("b.error"), type: "danger" });
    });

  const cell = "h-8 w-full rounded border border-border-strong bg-white px-1.5 text-[11.5px]";
  const num = cn(cell, "text-right tabular-nums");

  return (
    <section className="rounded-lg border border-brand/40 bg-surface p-3">
      <div className="mb-2 flex flex-wrap items-center gap-2">
        <h3 className="text-[13px] font-semibold">{t("acc.edit_title")}</h3>
        <span className="text-foreground-muted">{t("acc.edit_hint")}</span>
        <Button type="button" size="sm" variant="ghost" className="h-7 px-2 text-[11px]" onClick={() => setShut(new Set())}>
          <ChevronsUpDown /> {t("acc.open_all")}
        </Button>
        <Button type="button" size="sm" variant="ghost" className="h-7 px-2 text-[11px]" onClick={() => setShut(new Set(jobNos))}>
          <ChevronsDownUp /> {t("acc.shut_all")}
        </Button>
        <span className="ml-auto text-foreground-muted tabular-nums">
          {money(before)} → <b className="text-foreground">{money(total)}</b>
        </span>
        <Button type="button" size="sm" variant="outline" onClick={onClose} disabled={pending}>
          <X /> {t("acc.cancel")}
        </Button>
        <Button type="button" size="sm" onClick={save} disabled={pending || anyBad || !opts}>
          {pending ? <Loader2 className="animate-spin" /> : <Save />} {t("acc.save")}
        </Button>
      </div>
      {!opts ? (
        <Loader2 className="mx-auto my-6 size-5 animate-spin text-foreground-muted" />
      ) : (
        <div className="max-h-[36rem] overflow-auto rounded border border-border">
          <table className="w-full border-collapse text-[11.5px]">
            <thead>
              <tr className="sticky top-0 z-[2] bg-[#eef2f7]">
                <th className={`${th} min-w-56 text-left`}>{t("acc.item")}</th>
                <th className={`${th} min-w-32 text-left`}>{t("acc.detail")}</th>
                <th className={`${th} min-w-48 text-left`}>{t("acc.supplier")}</th>
                <th className={`${th} min-w-28 text-left`}>{t("acc.nominated")}</th>
                <th className={`${th} min-w-24 text-left`}>{t("acc.unit")}</th>
                <th className={`${th} w-24 text-right`}>{t("acc.rate")}</th>
                <th className={`${th} w-24 text-right`}>{t("acc.cost_dz")}</th>
                <th className={`${th} w-28 text-right`}>{t("acc.usd")}</th>
                <th className={`${th} w-24 text-right`}>{t("acc.issued")}</th>
                <th className={`${th} min-w-32 text-left`}>{t("acc.remarks")}</th>
                <th className={`${th} w-8`} />
              </tr>
            </thead>
            <tbody>
              {jobNos.map((job) => {
                const mine = rows.filter((r) => r.job_no === job);
                const open = !shut.has(job);
                const loose = mine.filter((r) => !(r.issued > 0)).length;
                return (
                  <Fragment key={job}>
                    <tr className="cursor-pointer bg-[#f1f5f9] font-semibold" onClick={() => toggle(job)}>
                      <td className={td} colSpan={7}>
                        <span className="inline-flex items-center gap-1">
                          {open ? <ChevronDown className="size-4" /> : <ChevronRight className="size-4" />}
                          {job}
                          {stylesOf[job]?.length ? <span className="font-normal"> · {stylesOf[job].join(", ")}</span> : null}
                          <span className="font-normal text-foreground-muted">({mine.length})</span>
                        </span>
                      </td>
                      <td className={`${td} text-right tabular-nums`}>{money(mine.reduce((a, r) => a + (amount(r.usd) || 0), 0))}</td>
                      <td className={td} colSpan={2} onClick={(e) => e.stopPropagation()}>
                        <Button
                          type="button"
                          size="sm"
                          variant="outline"
                          className="h-6 px-2 text-[11px]"
                          onClick={() => {
                            add(job);
                            setShut((s0) => {
                              const x = new Set(s0);
                              x.delete(job);
                              return x;
                            });
                          }}
                        >
                          <Plus /> {t("acc.add_line")}
                        </Button>
                      </td>
                      <td className={`${td} text-center`} onClick={(e) => e.stopPropagation()}>
                        <button
                          type="button"
                          disabled={!loose}
                          onClick={() => removeJob(job)}
                          title={t("acc.delete_job", { job })}
                          aria-label={t("acc.delete_job", { job })}
                          className="text-danger disabled:cursor-not-allowed disabled:text-foreground-subtle"
                        >
                          <Trash2 className="size-4" />
                        </button>
                      </td>
                    </tr>
                    {(open ? mine : []).map((r) => {
                      const items = r.accessory_item_id || !r.item ? itemOptions : [{ value: `name:${r.item}`, label: r.item, hint: t("acc.new_item") }, ...itemOptions];
                      const below = amount(r.usd) !== null && amount(r.usd) + 0.00005 < r.issued;
                      return (
                        <tr key={r.key} className={cn("odd:bg-white even:bg-[#f8fafc]", !r.id && "bg-[#eef2ff]")}>
                          <td className={`${td} p-1`}>
                            <SearchPick
                              options={items}
                              value={r.accessory_item_id ?? (r.item ? `name:${r.item}` : null)}
                              onChange={(o) => o && set(r.key, o.value.startsWith("name:") ? {} : { accessory_item_id: o.value, item: o.label, unit: r.unit || (opts.items.find((i) => i.id === o.value)?.unit ?? "") })}
                              placeholder={t("acc.item_pick")}
                              empty="—"
                              ariaLabel={`${t("acc.item")} ${job} ${r.item}`}
                              className={cn(!r.item.trim() && "rounded ring-1 ring-danger")}
                            />
                          </td>
                          <td className={`${td} p-1`}>
                            <input className={cell} value={r.detail} maxLength={255} onChange={(e) => set(r.key, { detail: e.target.value })} aria-label={`${t("acc.detail")} ${job} ${r.item}`} />
                          </td>
                          <td className={`${td} p-1`}>
                            <SearchPick
                              options={r.supplier_id || !r.supplier ? supplierOptions : [{ value: `name:${r.supplier}`, label: r.supplier }, ...supplierOptions]}
                              value={r.supplier_id ?? (r.supplier ? `name:${r.supplier}` : null)}
                              onChange={(o) => set(r.key, !o ? { supplier_id: null, supplier: "" } : o.value.startsWith("name:") ? {} : { supplier_id: o.value, supplier: o.label })}
                              placeholder={t("acc.supplier_pick")}
                              empty="—"
                              clearable
                              ariaLabel={`${t("acc.supplier")} ${job} ${r.item}`}
                            />
                          </td>
                          <td className={`${td} p-1`}>
                            <select className={cell} value={r.nominated} onChange={(e) => set(r.key, { nominated: e.target.value })} aria-label={`${t("acc.nominated")} ${job} ${r.item}`}>
                              <option value="">—</option>
                              {NOMINATED.map((x) => (
                                <option key={x} value={x}>
                                  {x}
                                </option>
                              ))}
                            </select>
                          </td>
                          <td className={`${td} p-1`}>
                            <UomSelect value={r.unit || null} onChange={(v) => set(r.key, { unit: v })} size="sm" aria-label={`${t("acc.unit")} ${job} ${r.item}`} />
                          </td>
                          <td className={`${td} p-1`}>
                            <input className={cn(num, Number.isNaN(amount(r.rate)) && "border-danger")} value={r.rate} inputMode="decimal" onChange={(e) => set(r.key, { rate: e.target.value })} aria-label={`${t("acc.rate")} ${job} ${r.item}`} />
                          </td>
                          <td className={`${td} p-1`}>
                            <input className={cn(num, Number.isNaN(amount(r.cost_dz)) && "border-danger")} value={r.cost_dz} inputMode="decimal" onChange={(e) => set(r.key, { cost_dz: e.target.value })} aria-label={`${t("acc.cost_dz")} ${job} ${r.item}`} />
                          </td>
                          <td className={`${td} p-1`} title={below ? t("acc.below_issued", { issued: money(r.issued) }) : undefined}>
                            <input
                              className={cn(num, "font-semibold", (below || amount(r.usd) === null || Number.isNaN(amount(r.usd))) && "border-danger bg-danger/5")}
                              value={r.usd}
                              inputMode="decimal"
                              onChange={(e) => set(r.key, { usd: e.target.value })}
                              aria-label={`${t("acc.usd")} ${job} ${r.item}`}
                            />
                          </td>
                          <td className={`${td} text-right tabular-nums text-foreground-muted`}>{r.issued ? money(r.issued) : "—"}</td>
                          <td className={`${td} p-1`}>
                            <input className={cell} value={r.remarks} maxLength={500} onChange={(e) => set(r.key, { remarks: e.target.value })} aria-label={`${t("acc.remarks")} ${job} ${r.item}`} />
                          </td>
                          <td className={`${td} text-center`}>
                            <button
                              type="button"
                              disabled={r.issued > 0}
                              onClick={() => remove(r.key)}
                              title={r.issued > 0 ? t("acc.issued_keep") : t("acc.remove_line")}
                              aria-label={`${t("acc.remove_line")} ${job} ${r.item}`}
                              className="text-danger disabled:cursor-not-allowed disabled:text-foreground-subtle"
                            >
                              <Trash2 className="size-4" />
                            </button>
                          </td>
                        </tr>
                      );
                    })}
                  </Fragment>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}

export { AccessoriesEditor };
