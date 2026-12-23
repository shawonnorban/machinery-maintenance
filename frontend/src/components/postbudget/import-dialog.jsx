"use client";

import { Fragment, useState, useTransition } from "react";
import { useRouter } from "next/navigation";
import { AlertTriangle, CheckCircle2, ChevronDown, ChevronRight, FileUp, Loader2, Upload } from "lucide-react";
import { cn } from "@/lib/utils";
import { Button } from "@/components/ui/button";
import { FileInput } from "@/components/ui/file-input";
import { Modal } from "@/components/ui/modal";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { money, n, th, td } from "./format";

/*
 * Post-Budget → Accessories Import (AnnotechERP 41, step 2). Upload the
 * merchandiser's cost sheet, pick the lot sheet (the one named by the
 * budget's quantity is picked first), and see it read: each column's field
 * (change one and it is remembered for the company), each job of the sheet
 * against the budget's jobs (into one of them, as a new job, or left out),
 * every item with its USD and what the PI columns already issued, and the
 * sheet's own Grand Total beside ours. Import replaces those jobs'
 * accessories.
 *
 * 2026-12-23 (user): a styled file picker that reads the workbook as soon as
 * it is chosen; several sheets ticked at once (their jobs listed together,
 * each with its sheet); each job ticked in or out, and all at once.
 */

const errorOf = (res, fallback) => Object.values(res?.errors ?? {})[0]?.[0] ?? res?.message ?? fallback;

function ImportDialog({ open, onOpenChange, budget, act }) {
  const t = useT("postbudget");
  const router = useRouter();
  const toast = useToastManager();
  const [file, setFile] = useState(null);
  const [upload, setUpload] = useState(null); // {token, file_name, sheets}
  const [sheets, setSheets] = useState([]); // the ticked sheets, in the workbook's order
  const [maps, setMaps] = useState([]); // maps[i] = column => field for sheets[i], the user's own choices
  const [assign, setAssign] = useState({}); // file job key => budget job no | NEW | SKIP
  const [plan, setPlan] = useState(null);
  const [options, setOptions] = useState({ create_items: true, create_suppliers: true, issues: true });
  const [openJobs, setOpenJobs] = useState(() => new Set());
  const [busy, setBusy] = useState("");
  const [pending, start] = useTransition();

  const reset = () => {
    setUpload(null);
    setPlan(null);
    setMaps([]);
    setAssign({});
    setSheets([]);
  };

  const send = async (chosen = file) => {
    if (!chosen) return;
    setBusy("upload");
    reset();
    const body = new FormData();
    body.append("file", chosen);
    const res = await fetch("/api/post-budget/import", { method: "POST", body, headers: { Accept: "application/json" } }).catch(() => null);
    const json = res ? await res.json().catch(() => null) : null;
    setBusy("");
    if (!res?.ok || !json?.data) return toast.add({ title: errorOf(json, t("import.error")), type: "danger" });
    setUpload(json.data);
    // The lot sheet named by the budget's quantity (52000 for a 52,000 pcs budget), else the first accessories sheet.
    const qty = String(Math.round(budget.totals.qty));
    const acc = json.data.sheets.filter((s) => s.heading_row);
    const pick = acc.find((s) => s.name.replace(/\D/g, "") === qty) ?? acc[0] ?? json.data.sheets[0];
    if (pick) {
      setSheets([pick.name]);
      read(json.data.token, [pick.name], [], {});
    }
  };

  const read = async (token, names, nextMaps, nextAssign) => {
    if (!names.length) return setPlan(null);
    setBusy("read");
    const res = await act("importPreview", budget.budget_no, { token, sheets: names, maps: names.map((_, i) => nextMaps[i] ?? {}), assign: nextAssign });
    setBusy("");
    if (res?.status === "success") setPlan(res.data);
    else {
      setPlan(null);
      toast.add({ title: errorOf(res, t("import.error")), type: "danger" });
    }
  };

  // A sheet ticked or unticked: the jobs are read again (their keys carry the sheet, so the choices start over).
  const toggleSheet = (name) => {
    const next = upload.sheets.map((s) => s.name).filter((x) => (x === name ? !sheets.includes(x) : sheets.includes(x)));
    setSheets(next);
    setMaps([]);
    setAssign({});
    read(upload.token, next, [], {});
  };
  const chooseField = (si, col, field) => {
    const next = sheets.map((_, i) => (i === si ? { ...(maps[i] ?? {}), [col]: field } : (maps[i] ?? {})));
    setMaps(next);
    read(upload.token, sheets, next, assign);
  };
  const chooseTarget = (key, target) => {
    const next = { ...assign, [key]: target };
    setAssign(next);
    read(upload.token, sheets, maps, next);
  };
  // Ticked in: its own job (or a new one), else the budget's first job; ticked out: left out.
  const inTarget = (j) => (j.default !== "SKIP" ? j.default : (plan.budget_jobs[0]?.job_no ?? (j.job_no ? "NEW" : "SKIP")));
  const tickJob = (j, on) => chooseTarget(j.key, on ? inTarget(j) : "SKIP");
  const tickAll = (on) => {
    const next = { ...assign };
    for (const j of plan.jobs) next[j.key] = on ? (j.target !== "SKIP" ? j.target : inTarget(j)) : "SKIP";
    setAssign(next);
    read(upload.token, sheets, maps, next);
  };

  const go = () =>
    start(async () => {
      const res = await act("importCommit", budget.budget_no, { token: upload.token, sheets, maps: sheets.map((_, i) => maps[i] ?? {}), assign, options, version: budget.version });
      if (res?.status === "success") {
        const d = res.data;
        toast.add({ title: t("import.done", { lines: d.lines, usd: n(d.usd, 2), issues: d.issues, issued: n(d.issued, 2) }), type: "success" });
        onOpenChange(false);
        reset();
        setFile(null);
        router.refresh();
      } else toast.add({ title: errorOf(res, t("import.error")), type: "danger" });
    });

  const toggleJob = (key) =>
    setOpenJobs((s) => {
      const next = new Set(s);
      next.has(key) ? next.delete(key) : next.add(key);
      return next;
    });

  const blocked = plan?.jobs.some((j) => j.target !== "SKIP" && j.blocked);
  const anyIn = plan?.jobs.some((j) => j.target !== "SKIP");
  const inCount = plan?.jobs.filter((j) => j.target !== "SKIP").length ?? 0;
  const many = sheets.length > 1;
  const select = "h-7 rounded border border-border-strong bg-surface px-1 text-[11.5px]";

  return (
    <Modal open={open} onOpenChange={onOpenChange} title={t("import.title", { no: budget.budget_no })} className="max-w-[min(96vw,80rem)]">
      <div className="flex flex-col gap-3 text-[12px]">
        {/* 1 · the workbook and its sheets */}
        <div className="flex flex-col gap-3 rounded border border-border bg-surface-muted/40 p-3">
          <div className="flex flex-wrap items-end gap-3">
            <label className="flex flex-col gap-1">
              <span className="font-semibold">{t("import.file")}</span>
              <FileInput
                accept=".xlsx"
                className="h-8 w-96 text-[12px] file:text-[12px]"
                onChange={(e) => {
                  const f = e.target.files?.[0] ?? null;
                  setFile(f);
                  if (f) send(f);
                }}
                aria-label={t("import.choose_file")}
                title={t("import.choose_file")}
              />
            </label>
            <Button type="button" size="sm" variant="outline" onClick={() => send()} disabled={!file || busy !== ""}>
              {busy === "upload" ? <Loader2 className="animate-spin" /> : <Upload />} {busy === "upload" ? t("import.uploading") : t("import.upload")}
            </Button>
            {upload ? <span className="pb-1.5 text-foreground-muted">{upload.file_name}</span> : null}
            {busy === "read" ? (
              <span className="flex items-center gap-1 pb-1.5 text-foreground-muted">
                <Loader2 className="size-4 animate-spin" /> {t("import.reading")}
              </span>
            ) : null}
          </div>
          {upload ? (
            <div className="flex flex-col gap-1.5">
              <span className="font-semibold">
                {t("import.sheets")} <span className="font-normal text-foreground-muted">— {t("import.sheets_pick")} ({t("import.sheets_n", { n: sheets.length })})</span>
              </span>
              <div className="flex flex-wrap gap-1.5">
                {upload.sheets.map((s) => {
                  const on = sheets.includes(s.name);
                  return (
                    <label
                      key={s.name}
                      className={cn(
                        "flex cursor-pointer items-center gap-1.5 rounded border px-2 py-1 text-[11.5px]",
                        on ? "border-brand bg-brand-subtle text-brand-hover" : "border-border-strong bg-surface",
                        !s.heading_row && !on && "text-foreground-muted",
                      )}
                    >
                      <input type="checkbox" checked={on} disabled={busy !== ""} onChange={() => toggleSheet(s.name)} aria-label={`${t("import.sheet")} ${s.name}`} />
                      {s.name}
                      <span className={cn("rounded px-1 text-[10px]", s.heading_row ? "bg-[#dcfce7] text-[#166534]" : "bg-surface-muted text-foreground-muted")}>{s.heading_row ? t("import.acc_sheet") : t("import.other_sheet")}</span>
                    </label>
                  );
                })}
              </div>
            </div>
          ) : null}
        </div>
        {upload && !plan && busy === "" ? <p className="text-foreground-muted">{t("import.sheet_hint")}</p> : null}

        {plan ? (
          <>
            {plan.warnings.length ? (
              <div className="rounded border border-[#f59e0b]/40 bg-[#fffbeb] p-2 text-[#92400e]">
                {plan.warnings.map((w) => (
                  <div key={w} className="flex items-center gap-1">
                    <AlertTriangle className="size-3.5" /> {t(`import.warn.${w}`)}
                  </div>
                ))}
              </div>
            ) : null}

            {/* 2 · totals against the sheet's own */}
            <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
              <Total label={t("import.our_total")} value={money(plan.totals.all_usd)} sub={`${plan.totals.items} ${t("import.items")}`} />
              <Total
                label={t("import.file_total")}
                value={plan.totals.file_value === null ? "—" : money(plan.totals.file_value)}
                sub={plan.totals.value_ok === null ? t("import.not_found") : plan.totals.value_ok ? t("import.match") : t("import.mismatch")}
                tone={plan.totals.value_ok === null ? "muted" : plan.totals.value_ok ? "ok" : "bad"}
              />
              <Total
                label={t("import.issued")}
                value={money(plan.totals.all_issued)}
                sub={plan.totals.file_purchase === null ? (plan.file.pi.length ? t("import.pi_cols", { list: plan.file.pi.join(", ") }) : "—") : `${t("import.file_total")}: ${money(plan.totals.file_purchase)}`}
                tone={plan.totals.purchase_ok === false ? "bad" : "muted"}
              />
              <Total label={t("import.balance")} value={money(plan.totals.all_usd - plan.totals.all_issued)} sub={plan.totals.no_value ? t("import.no_value_rows", { n: plan.totals.no_value }) : ""} tone={plan.totals.no_value ? "bad" : "muted"} />
            </div>

            {/* 3 · columns */}
            <details className="rounded border border-border p-2" open={plan.warnings.some((w) => w !== "no_job")}>
              <summary className="cursor-pointer font-semibold">
                {t("import.columns")} <span className="font-normal text-foreground-muted">— {t("import.columns_hint")}</span>
              </summary>
              {(plan.files ?? [plan.file]).map((f, si) => (
                <div key={f.sheet} className="mt-2">
                  {many ? <div className="mb-1 font-semibold text-brand-hover">{f.sheet}</div> : null}
                  <div className="grid gap-x-4 gap-y-1 sm:grid-cols-2 lg:grid-cols-3">
                    {f.headings.map((h) => (
                      <label key={h.col} className="flex items-center gap-2">
                        <span className="w-8 shrink-0 text-right font-mono text-foreground-muted">{h.col}</span>
                        <span className="min-w-0 flex-1 truncate" title={h.text}>
                          {h.text}
                        </span>
                        {h.field === "PI" && !maps[si]?.[h.col] ? (
                          <span className="rounded bg-[#e0e7ff] px-1.5 text-[11px] text-[#3730a3]">{t("import.pi")}</span>
                        ) : (
                          <select className={cn(select, "w-44")} value={maps[si]?.[h.col] ?? h.field ?? ""} onChange={(e) => chooseField(si, h.col, e.target.value || "IGNORE")} aria-label={`${many ? `${f.sheet} ` : ""}${h.col} ${h.text}`}>
                            <option value="">{t("import.ignore")}</option>
                            {plan.fields.map((x) => (
                              <option key={x} value={x}>
                                {t(`import.fields.${x}`)}
                              </option>
                            ))}
                          </select>
                        )}
                      </label>
                    ))}
                  </div>
                </div>
              ))}
            </details>

            {/* 4 · jobs and their items */}
            <div className="max-h-[45vh] overflow-auto rounded border border-border">
              <table className="w-full border-collapse text-[11.5px]">
                <thead>
                  <tr className="sticky top-0 z-[1] bg-[#1e3a5f] text-white">
                    <th className={`${th} w-6`} />
                    <th className={`${th} w-8 text-center`} title={t("import.jobs_n", { n: inCount, of: plan.jobs.length })}>
                      <input
                        type="checkbox"
                        checked={inCount === plan.jobs.length && inCount > 0}
                        ref={(el) => el && (el.indeterminate = inCount > 0 && inCount < plan.jobs.length)}
                        onChange={(e) => tickAll(e.target.checked)}
                        disabled={busy !== ""}
                        aria-label={t("import.pick_all")}
                      />
                    </th>
                    {many ? <th className={`${th} text-left`}>{t("import.sheet_col")}</th> : null}
                    <th className={`${th} text-left`}>{t("f.job_no")}</th>
                    <th className={`${th} text-left`}>{t("f.style")}</th>
                    <th className={`${th} text-right`}>{t("f.qty")}</th>
                    <th className={`${th} text-left`}>{t("import.into")}</th>
                    <th className={`${th} text-right`}>{t("import.items")}</th>
                    <th className={`${th} text-right`}>{t("import.usd")}</th>
                    <th className={`${th} text-right`}>{t("import.issued")}</th>
                    <th className={`${th} text-right`}>{t("import.balance")}</th>
                  </tr>
                </thead>
                <tbody>
                  {plan.jobs.map((j) => {
                    const shown = openJobs.has(j.key);
                    return (
                      <Fragment key={j.key}>
                        <tr className={cn("bg-white", j.target === "SKIP" && "text-foreground-muted", j.blocked && j.target !== "SKIP" && "bg-danger/5")}>
                          <td className={`${td} text-center`}>
                            <button type="button" onClick={() => toggleJob(j.key)} aria-label={j.label}>
                              {shown ? <ChevronDown className="size-4" /> : <ChevronRight className="size-4" />}
                            </button>
                          </td>
                          <td className={`${td} text-center`}>
                            <input type="checkbox" checked={j.target !== "SKIP"} disabled={busy !== "" || (j.target === "SKIP" && inTarget(j) === "SKIP")} onChange={(e) => tickJob(j, e.target.checked)} aria-label={t("import.pick_job", { job: j.label })} />
                          </td>
                          {many ? <td className={`${td} whitespace-nowrap text-foreground-muted`}>{j.sheet}</td> : null}
                          <td className={`${td} font-semibold`}>{j.label}</td>
                          <td className={td}>{j.style}</td>
                          <td className={`${td} text-right tabular-nums`}>{n(j.order_qty)}</td>
                          <td className={td}>
                            <select className={cn(select, "w-52")} value={j.target} onChange={(e) => chooseTarget(j.key, e.target.value)} aria-label={`${t("import.into")} ${j.label}`}>
                              {plan.budget_jobs.map((b) => (
                                <option key={b.job_no} value={b.job_no}>
                                  {b.job_no}
                                  {b.style ? ` · ${b.style}` : ""}
                                </option>
                              ))}
                              {j.job_no ? <option value="NEW">{t("import.new_job")}</option> : null}
                              <option value="SKIP">{t("import.skip")}</option>
                            </select>
                            {j.target !== "SKIP" && j.replaces ? <div className="text-[11px] text-[#b45309]">{t("import.replaces", { n: j.replaces })}</div> : null}
                            {j.target !== "SKIP" && j.also?.length ? <div className="text-[11px] text-[#b45309]">{t("import.also", { list: j.also.join(", ") })}</div> : null}
                            {j.taken_in ? <div className="text-[11px] text-[#b45309]">{t("import.taken", { budget: j.taken_in })}</div> : null}
                            {j.blocked && j.target !== "SKIP" ? <div className="text-[11px] text-danger">{t(`import.v.${j.blocked}`, { job: j.label })}</div> : null}
                          </td>
                          <td className={`${td} text-right tabular-nums`}>{j.items.length}</td>
                          <td className={`${td} text-right tabular-nums`}>{money(j.usd)}</td>
                          <td className={`${td} text-right tabular-nums`}>{money(j.issued)}</td>
                          <td className={`${td} text-right tabular-nums`}>{money(j.usd - j.issued)}</td>
                        </tr>
                        {shown
                          ? j.items.map((it) => (
                              <tr key={`${j.key}-${it.row}`} className="bg-[#f8fafc] text-[11px]">
                                <td className={`${td} text-right text-foreground-subtle`}>{it.row}</td>
                                <td className={td} colSpan={many ? 4 : 3}>
                                  <span className="font-semibold">{it.item}</span>
                                  {it.detail ? <span className="text-foreground-muted"> · {it.detail}</span> : null}
                                  {!it.item_known ? <span className="ml-1 rounded bg-[#fef3c7] px-1 text-[10px] text-[#92400e]">{t("import.unknown")}</span> : null}
                                </td>
                                <td className={`${td} text-right tabular-nums`}>{it.cost_dz !== null ? n(it.cost_dz, 4) : ""}</td>
                                <td className={td}>
                                  {it.supplier}
                                  {it.supplier && !it.supplier_known ? <span className="ml-1 rounded bg-[#fef3c7] px-1 text-[10px] text-[#92400e]">{t("import.unknown")}</span> : null}
                                  {it.unit ? <span className="text-foreground-muted"> · {it.unit}</span> : null}
                                </td>
                                <td className={`${td} text-right text-foreground-muted`} title={it.issues.map((x) => `${x.ref}: ${x.usd}`).join("\n")}>
                                  {it.issues.length ? it.issues.map((x) => x.ref).join(", ") : ""}
                                </td>
                                <td className={cn(td, "text-right tabular-nums", it.usd === null && "bg-danger/10")} title={it.worked_out ? t("import.worked") : undefined}>
                                  {it.usd === null ? "—" : money(it.usd)}
                                  {it.worked_out ? "*" : ""}
                                </td>
                                <td className={`${td} text-right tabular-nums`}>{money(it.issued)}</td>
                                <td className={cn(td, "text-right tabular-nums", it.balance < 0 && "text-danger")}>{money(it.balance)}</td>
                              </tr>
                            ))
                          : null}
                      </Fragment>
                    );
                  })}
                </tbody>
              </table>
            </div>

            {/* 5 · masters and earlier issues */}
            <div className="flex flex-wrap items-center gap-x-5 gap-y-1">
              {plan.new_items.length ? (
                <label className="flex items-center gap-1.5" title={plan.new_items.slice(0, 40).join(", ")}>
                  <input type="checkbox" checked={options.create_items} onChange={(e) => setOptions((o) => ({ ...o, create_items: e.target.checked }))} />
                  {t("import.opt_items")} <span className="text-foreground-muted">({t("import.new_items", { n: plan.new_items.length })})</span>
                </label>
              ) : null}
              {plan.new_suppliers.length ? (
                <label className="flex items-center gap-1.5" title={plan.new_suppliers.join(", ")}>
                  <input type="checkbox" checked={options.create_suppliers} onChange={(e) => setOptions((o) => ({ ...o, create_suppliers: e.target.checked }))} />
                  {t("import.opt_suppliers")} <span className="text-foreground-muted">({t("import.new_suppliers", { n: plan.new_suppliers.length })})</span>
                </label>
              ) : null}
              {plan.file.pi.length ? (
                <label className="flex items-center gap-1.5">
                  <input type="checkbox" checked={options.issues} onChange={(e) => setOptions((o) => ({ ...o, issues: e.target.checked }))} />
                  {t("import.opt_issues")} <span className="text-foreground-muted">({plan.file.pi.length})</span>
                </label>
              ) : null}
              <Button type="button" className="ml-auto" onClick={go} disabled={pending || busy !== "" || blocked || !anyIn}>
                {pending ? <Loader2 className="animate-spin" /> : <FileUp />} {pending ? t("import.importing") : t("import.go")}
              </Button>
            </div>
          </>
        ) : null}
      </div>
    </Modal>
  );
}

function Total({ label, value, sub, tone = "muted" }) {
  return (
    <div className={cn("rounded border px-3 py-2", tone === "ok" ? "border-[#16a34a]/40 bg-[#f0fdf4]" : tone === "bad" ? "border-danger/40 bg-danger/5" : "border-border bg-surface-muted/40")}>
      <div className="text-[11px] text-foreground-muted">{label}</div>
      <div className="text-[15px] font-semibold tabular-nums">{value}</div>
      {sub ? (
        <div className={cn("flex items-center gap-1 text-[11px]", tone === "ok" ? "text-[#166534]" : tone === "bad" ? "text-danger" : "text-foreground-muted")}>
          {tone === "ok" ? <CheckCircle2 className="size-3" /> : tone === "bad" ? <AlertTriangle className="size-3" /> : null}
          {sub}
        </div>
      ) : null}
    </div>
  );
}

export { ImportDialog };
