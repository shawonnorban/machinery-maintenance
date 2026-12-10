"use client";

import { useMemo, useState, useTransition } from "react";
import { Ban, Loader2, PackageCheck, RefreshCw } from "lucide-react";
import { cn } from "@/lib/utils";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { Modal } from "@/components/ui/modal";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { amount, money, th, td } from "./format";
import { SearchPick } from "./search-pick";

/*
 * Post-Budget → Issue (AnnotechERP 41, step 3), for Commercial / Store. One
 * page: pick the contract (its heads' budget / issued / balance come up),
 * pick an item — a head, or an accessory item — and tick the jobs that have
 * it: each is filled with its balance; type less for a partial issue, or more
 * when the budget must be exceeded (user, 2026-12-06: allowed, confirmed,
 * then shown red). Then the supplier, the PI / WO number and the date, and
 * Issue. The contract's issues are listed under it; a wrong one is
 * cancelled with a reason. Nothing is listed until a head is clicked
 * (user, 2026-12-07): a head opens its items (Accessories: each item; any
 * other head: straight to its jobs). Yarn and Woven Fabric are issued by
 * contract: one line for all the jobs, shared over them when saved.
 */

const errorOf = (res, fallback) => Object.values(res?.errors ?? {})[0]?.[0] ?? res?.message ?? fallback;
const tone = (v) => (v < -0.004 ? "text-danger" : v > 0.004 ? "" : "text-foreground-muted");

function IssueScreen({ contracts, suppliers = [], initial, today, act, readOnly = false }) {
  const t = useT("postbudget");
  const toast = useToastManager();
  const [data, setData] = useState(initial);
  const [loading, setLoading] = useState(false);
  const [itemKey, setItemKey] = useState(null);
  const [headFilter, setHeadFilter] = useState("");
  const [find, setFind] = useState("");
  const [amounts, setAmounts] = useState({}); // line id => typed USD (ticked lines only)
  const [supplier, setSupplier] = useState(null);
  const [ref, setRef] = useState("");
  const [date, setDate] = useState(today);
  const [remarks, setRemarks] = useState("");
  const [askOver, setAskOver] = useState(null);
  const [cancelOf, setCancelOf] = useState(null);
  const [reason, setReason] = useState("");
  const [pending, start] = useTransition();

  const load = async (no) => {
    setLoading(true);
    const res = await act("issueContract", no);
    setLoading(false);
    if (res?.status === "success") {
      setData(res.data);
      // The contract in the address (its number), so the page can be bookmarked; no reload.
      window.history.replaceState(null, "", `${window.location.pathname}?contract=${encodeURIComponent(res.data.contract_no)}`);
    } else toast.add({ title: errorOf(res, t("issue.error")), type: "danger" });
  };
  const pickContract = (o) => {
    if (!o) return;
    setItemKey(null);
    setHeadFilter("");
    setAmounts({});
    setSupplier(null);
    load(o.value);
  };

  const headName = (h) => t(`heads.${h}`);
  const itemName = (i) => (i.head === "ACC" ? i.name : headName(i.head));
  const items = useMemo(() => {
    const needle = find.trim().toLowerCase();
    // Nothing until a head is clicked (user, 2026-12-07).
    return headFilter ? (data?.items ?? []).filter((i) => i.head === headFilter && (!needle || itemName(i).toLowerCase().includes(needle))) : [];
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [data, headFilter, find]);
  const item = data?.items.find((i) => i.key === itemKey) ?? null;
  const supplierOptions = useMemo(() => suppliers.map((s) => ({ value: s.id, label: s.name })), [suppliers]);

  const tick = (l) => {
    setAmounts((a) => {
      const next = { ...a };
      if (l.line_id in next) delete next[l.line_id];
      else next[l.line_id] = l.balance > 0 ? String(Math.round(l.balance * 100) / 100) : "";
      return next;
    });
    // The budget's supplier for the item, when the ticked lines share one.
    if (!supplier && l.supplier_id) {
      const s = suppliers.find((x) => x.id === l.supplier_id);
      if (s) setSupplier({ value: s.id, label: s.name });
    }
  };
  const lineOf = (id) => data?.items.flatMap((i) => i.lines).find((l) => l.line_id === id);
  const chosen = Object.entries(amounts).map(([id, v]) => ({ id, line: lineOf(id), usd: amount(v) }));
  const pickHead = (h) => {
    const next = headFilter === h ? "" : h;
    setHeadFilter(next);
    setFind("");
    setAmounts({});
    setSupplier(null);
    // A head with one item (all but Accessories) opens its jobs at once.
    const only = next ? (data?.items ?? []).filter((i) => i.head === next) : [];
    setItemKey(only.length === 1 ? only[0].key : null);
  };
  const jobsOf = (l) => (l.pool ? t("issue.all_jobs", { n: l.jobs?.length ?? 0 }) : l.job_no);
  const bad = chosen.some((c) => c.usd === null || Number.isNaN(c.usd) || c.usd <= 0);
  const total = chosen.reduce((a, c) => a + (c.usd > 0 ? c.usd : 0), 0);
  const overs = chosen.filter((c) => c.line && c.usd > 0 && c.usd - c.line.balance >= 0.005);
  const overBy = overs.reduce((a, c) => a + (c.usd - Math.max(c.line.balance, 0)), 0);

  const send = (confirm) =>
    start(async () => {
      const res = await act("issue", {
        contract_no: data.contract_no, issue_date: date, supplier_id: supplier?.value ?? null, ref_no: ref.trim() || null, remarks: remarks.trim() || null,
        confirm_over: confirm, lines: chosen.map((c) => (c.line?.pool ? { pool: c.line.pool, usd: c.usd } : { line_id: c.id, usd: c.usd })),
      });
      setAskOver(null);
      if (res?.status === "success") {
        toast.add({ title: t("issue.done", { no: res.data.issue_no, usd: money(res.data.usd).replace("$", "") }), type: "success" });
        if (confirm) toast.add({ title: t("issue.over", { usd: money(overBy) }), type: "warning" });
        setAmounts({});
        setRef("");
        setRemarks("");
        await load(data.contract_no);
      } else toast.add({ title: errorOf(res, t("issue.error")), type: "danger" });
    });
  const issue = () => {
    if (!chosen.length || bad) return toast.add({ title: t("issue.nothing"), type: "danger" });
    if (overs.length) return setAskOver({ n: overs.length, usd: overBy });
    send(false);
  };
  const cancel = () =>
    start(async () => {
      const res = await act("cancelIssue", cancelOf, reason.trim());
      if (res?.status === "success") {
        toast.add({ title: t("issue.cancel_done", { no: cancelOf }), type: "success" });
        setCancelOf(null);
        setReason("");
        await load(data.contract_no);
      } else toast.add({ title: errorOf(res, t("issue.error")), type: "danger" });
    });

  const contractOptions = contracts.map((c) => ({ value: c.contract_no, label: c.contract_no, hint: `${c.buyer ?? ""} · ${money(c.balance)}` }));
  const input = "h-8 rounded border border-border-strong bg-surface px-2 text-[12px]";

  return (
    <div className="flex flex-col gap-3 pb-6 text-[12px]">
      <section className="rounded-lg border border-border bg-surface p-3">
        <div className="flex flex-wrap items-end gap-3">
          <label className="flex min-w-80 flex-col gap-1">
            <span className="font-semibold">{t("issue.contract")}</span>
            <SearchPick options={contractOptions} value={data?.contract_no ?? null} onChange={pickContract} placeholder={t("issue.pick")} empty={t("issue.no_contracts")} ariaLabel={t("issue.contract")} />
          </label>
          {data ? (
            <span className="pb-1.5 text-foreground-muted">
              <b className="text-foreground">{data.buyer}</b> · {t("issue.budgets", { list: data.budgets.join(", ") })}
            </span>
          ) : null}
          {loading ? <Loader2 className="mb-2 size-4 animate-spin text-foreground-muted" /> : null}
          {data ? (
            <Button type="button" size="sm" variant="outline" className="ml-auto" onClick={() => load(data.contract_no)} disabled={loading}>
              <RefreshCw /> {t("issue.refresh")}
            </Button>
          ) : null}
        </div>
        {data ? (
          <div className="mt-3 grid gap-2 sm:grid-cols-3 lg:grid-cols-8">
            {data.heads
              .filter((h) => h.usd || h.issued)
              .map((h) => (
                <button
                  type="button"
                  key={h.head}
                  onClick={() => pickHead(h.head)}
                  className={cn("rounded border px-2 py-1.5 text-left", headFilter === h.head ? "border-brand bg-brand-subtle" : "border-border bg-surface-muted/40", h.balance < -0.004 && "border-danger/50")}
                >
                  <div className="font-semibold">{headName(h.head)}</div>
                  <div className="text-[11px] text-foreground-muted tabular-nums">
                    {money(h.usd)} · {t("issue.issued")} {money(h.issued)}
                  </div>
                  <div className={cn("font-semibold tabular-nums", tone(h.balance))}>
                    {t("issue.balance")} {money(h.balance)}
                  </div>
                </button>
              ))}
          </div>
        ) : null}
      </section>

      {/* Step 6: budgets whose pre-budget is being revised take no issue till they follow it. */}
      {data?.held?.length ? (
        <p className="rounded-lg border border-[#fcd34d] bg-[#fefce8] px-3 py-2 text-[#854d0e]">{t("rv.held_banner", { list: data.held.map((h) => `${h.budget_no} (${h.pre_no})`).join(", ") })}</p>
      ) : null}

      {data ? (
        <div className="grid gap-3 lg:grid-cols-[minmax(16rem,22rem)_1fr]">
          {/* Items */}
          <section className="flex flex-col rounded-lg border border-border bg-surface p-3">
            <div className="mb-2 flex items-center gap-2">
              <h3 className="text-[13px] font-semibold">{t("issue.items")}</h3>
              {headFilter ? <span className="text-foreground-muted">{headName(headFilter)}</span> : null}
            </div>
            {!headFilter ? <p className="rounded border border-dashed border-border px-3 py-8 text-center text-foreground-muted">{t("issue.pick_head")}</p> : null}
            {headFilter === "ACC" ? <input className={cn(input, "mb-2")} value={find} onChange={(e) => setFind(e.target.value)} placeholder={t("issue.filter")} aria-label={t("issue.filter")} /> : null}
            <div className={cn("max-h-[32rem] overflow-auto rounded border border-border", !headFilter && "hidden")}>
              {items.map((i) => (
                <button
                  type="button"
                  key={i.key}
                  onClick={() => {
                    setItemKey(i.key);
                    setAmounts({});
                    setSupplier(null);
                  }}
                  className={cn("flex w-full items-center justify-between gap-2 border-b border-border px-2 py-1.5 text-left last:border-b-0 hover:bg-surface-muted", itemKey === i.key && "bg-brand-subtle")}
                >
                  <span className="min-w-0">
                    <span className="block truncate font-semibold">{itemName(i)}</span>
                    <span className="text-[11px] text-foreground-muted">
                      {i.head === "ACC" ? `${headName("ACC")} · ` : ""}
                      {i.lines.length} · {money(i.usd)}
                    </span>
                  </span>
                  <span className={cn("shrink-0 font-semibold tabular-nums", tone(i.balance))}>{money(i.balance)}</span>
                </button>
              ))}
            </div>
            {headFilter ? <p className="mt-2 text-[11px] text-foreground-muted">{t("issue.items_hint")}</p> : null}
          </section>

          {/* Jobs of the item, and the issue form */}
          <section className="rounded-lg border border-border bg-surface p-3">
            {item ? (
              <>
                <div className="mb-2">
                  <h3 className="text-[13px] font-semibold">{t("issue.jobs", { item: itemName(item) })}</h3>
                  <p className="text-foreground-muted">{item.lines[0]?.pool ? t("issue.by_contract", { item: itemName(item) }) : t("issue.jobs_hint")}</p>
                </div>
                <div className="overflow-x-auto">
                  <table className="w-full border-collapse text-[11.5px]">
                    <thead>
                      <tr className="bg-[#1e3a5f] text-white">
                        {readOnly ? null : <th className={`${th} w-8`} />}
                        <th className={`${th} text-left`}>{t("issue.f.job_no")}</th>
                        <th className={`${th} text-left`}>{t("f.style")}</th>
                        <th className={`${th} text-left`}>{t("issue.f.budget_no")}</th>
                        <th className={`${th} text-left`}>{t("issue.supplier")}</th>
                        <th className={`${th} text-right`}>{t("issue.budget")}</th>
                        <th className={`${th} text-right`}>{t("issue.issued")}</th>
                        <th className={`${th} text-right`}>{t("issue.balance")}</th>
                        {readOnly ? null : <th className={`${th} text-right`}>{t("issue.this_issue")}</th>}
                      </tr>
                    </thead>
                    <tbody>
                      {item.lines.map((l) => {
                        const on = l.line_id in amounts;
                        const typed = on ? amount(amounts[l.line_id]) : null;
                        const over = on && typed > 0 && typed - l.balance >= 0.005;
                        return (
                          <tr key={l.line_id} className={on ? "bg-brand-subtle" : "odd:bg-white even:bg-[#f8fafc]"}>
                            {readOnly ? null : (
                              <td className={`${td} text-center`}>
                                <input type="checkbox" checked={on} disabled={l.held} title={l.held ? t("rv.held_line") : undefined} onChange={() => tick(l)} aria-label={jobsOf(l)} />
                              </td>
                            )}
                            <td className={`${td} font-semibold`} title={l.pool ? l.jobs?.join(", ") : undefined}>
                              {jobsOf(l)}
                              {l.pool ? <span className="block max-w-80 text-[11px] font-normal text-foreground-muted">{l.jobs?.join(", ")}</span> : null}
                              {l.detail ? <span className="font-normal text-foreground-muted"> · {l.detail}</span> : null}
                            </td>
                            <td className={td}>{l.style}</td>
                            <td className={`${td} text-foreground-muted`}>{l.budget_no}</td>
                            <td className={td}>{l.supplier}</td>
                            <td className={`${td} text-right tabular-nums`}>{money(l.usd)}</td>
                            <td className={`${td} text-right tabular-nums`}>{l.issued ? money(l.issued) : "—"}</td>
                            <td className={cn(td, "text-right font-semibold tabular-nums", tone(l.balance))}>{money(l.balance)}</td>
                            {readOnly ? null : (
                            <td className={`${td} p-0`}>
                              <input
                                className={cn("h-7 w-28 rounded border border-transparent bg-transparent px-1 text-right tabular-nums focus:border-brand focus:bg-white focus:outline-none disabled:opacity-40", over && "bg-danger/10 text-danger", on && (typed === null || Number.isNaN(typed)) && "border-danger")}
                                value={on ? amounts[l.line_id] : ""}
                                disabled={!on}
                                inputMode="decimal"
                                onChange={(e) => setAmounts((a) => ({ ...a, [l.line_id]: e.target.value }))}
                                aria-label={`${t("issue.this_issue")} ${jobsOf(l)}`}
                                title={over ? t("issue.over", { usd: money(typed - Math.max(l.balance, 0)) }) : undefined}
                              />
                            </td>
                            )}
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>

                {readOnly ? null : (
                <div className="mt-3 grid gap-3 md:grid-cols-[minmax(14rem,2fr)_minmax(10rem,1.3fr)_9.5rem_minmax(10rem,1.5fr)_auto] md:items-end">
                  <label className="flex flex-col gap-1">
                    <span className="font-semibold">{t("issue.supplier")}</span>
                    <SearchPick options={supplierOptions} value={supplier?.value ?? null} onChange={setSupplier} placeholder={t("issue.supplier_pick")} empty="—" clearable ariaLabel={t("issue.supplier")} />
                  </label>
                  <label className="flex flex-col gap-1">
                    <span className="font-semibold">{t("issue.ref")}</span>
                    <input className={input} value={ref} maxLength={120} onChange={(e) => setRef(e.target.value)} />
                  </label>
                  <label className="flex flex-col gap-1">
                    <span className="font-semibold">{t("issue.date")}</span>
                    <input type="date" className={input} value={date} onChange={(e) => setDate(e.target.value)} />
                  </label>
                  <label className="flex flex-col gap-1">
                    <span className="font-semibold">{t("issue.remarks")}</span>
                    <input className={input} value={remarks} maxLength={1000} onChange={(e) => setRemarks(e.target.value)} />
                  </label>
                  <div className="flex flex-col items-end gap-1">
                    <span className={cn("font-semibold tabular-nums", overs.length && "text-danger")}>
                      {money(total)}
                      {overs.length ? ` · ${t("issue.over", { usd: money(overBy) })}` : ""}
                    </span>
                    <Button type="button" onClick={issue} disabled={pending || !chosen.length}>
                      {pending ? <Loader2 className="animate-spin" /> : <PackageCheck />} {pending ? t("issue.going") : t("issue.go")}
                    </Button>
                  </div>
                </div>
                )}
              </>
            ) : (
              <p className="py-10 text-center text-foreground-muted">{headFilter ? t("issue.items_hint") : t("issue.head_hint")}</p>
            )}
          </section>
        </div>
      ) : null}

      {data ? <IssueRows title={t("issue.recent")} rows={data.recent} canCancel={data.can_cancel && !readOnly} onCancel={setCancelOf} t={t} /> : null}

      <ConfirmDialog
        open={askOver !== null}
        onOpenChange={(o) => !o && setAskOver(null)}
        title={t("issue.over_title")}
        description={askOver ? t("issue.over_text", { usd: money(askOver.usd).replace("$", ""), n: askOver.n }) : ""}
        confirmLabel={t("issue.over_go")}
        loading={pending}
        onConfirm={() => send(true)}
      />
      <Modal open={cancelOf !== null} onOpenChange={(o) => !o && setCancelOf(null)} title={t("issue.cancel_title", { no: cancelOf ?? "" })}>
        <label className="flex flex-col gap-1 text-[12px]">
          <span className="font-semibold">{t("issue.cancel_reason")}</span>
          <textarea className="min-h-20 rounded border border-border-strong p-2" value={reason} maxLength={500} onChange={(e) => setReason(e.target.value)} />
        </label>
        <div className="mt-3 flex justify-end">
          <Button type="button" variant="outline" className="text-danger" disabled={pending || reason.trim().length < 3} onClick={cancel}>
            {pending ? <Loader2 className="animate-spin" /> : <Ban />} {t("issue.cancel")}
          </Button>
        </div>
      </Modal>
    </div>
  );
}

/** Issue lines as a table (the contract's on the Issue page; the Issue Log uses it too). */
function IssueRows({ title, rows, canCancel, onCancel, t, footer }) {
  const total = rows.filter((r) => !r.cancelled).reduce((a, r) => a + r.usd, 0);
  return (
    <section className="rounded-lg border border-border bg-surface p-3">
      {title ? (
        <h3 className="mb-2 text-[13px] font-semibold">
          {title} <span className="font-normal text-foreground-muted">({t("issue.rows", { n: rows.length })})</span>
        </h3>
      ) : null}
      {rows.length === 0 ? (
        <p className="py-4 text-center text-foreground-muted">{t("issue.no_recent")}</p>
      ) : (
        <div className="max-h-[36rem] overflow-auto rounded border border-border">
          <table className="w-full border-collapse text-[11.5px]">
            <thead>
              <tr className="sticky top-0 z-[1] bg-[#eef2f7]">
                <th className={`${th} text-left`}>{t("issue.f.date")}</th>
                <th className={`${th} text-left`}>{t("issue.f.issue_no")}</th>
                <th className={`${th} text-left`}>{t("issue.f.contract")}</th>
                <th className={`${th} text-left`}>{t("issue.f.job_no")}</th>
                <th className={`${th} text-left`}>{t("issue.f.item")}</th>
                <th className={`${th} text-left`}>{t("issue.f.supplier")}</th>
                <th className={`${th} text-left`}>{t("issue.f.ref")}</th>
                <th className={`${th} text-right`}>{t("issue.f.usd")}</th>
                <th className={`${th} text-left`}>{t("issue.f.by")}</th>
                {canCancel ? <th className={`${th} w-16`} /> : null}
              </tr>
            </thead>
            <tbody>
              {rows.map((r, i) => {
                const first = i === 0 || rows[i - 1].issue_no !== r.issue_no;
                return (
                  <tr key={r.id} className={cn("odd:bg-white even:bg-[#f8fafc]", r.cancelled && "text-foreground-subtle line-through")} title={r.cancelled ? t("issue.cancelled_by", { name: r.cancelled_by ?? "—", reason: r.cancel_reason ?? "" }) : (r.remarks ?? undefined)}>
                    <td className={`${td} whitespace-nowrap`}>{r.date}</td>
                    <td className={`${td} font-semibold whitespace-nowrap`}>
                      {r.issue_no}
                      {r.source === "IMPORT" ? <span className="ml-1 rounded bg-[#e0e7ff] px-1 text-[10px] font-normal text-[#3730a3] no-underline">{t("issue.sources.IMPORT")}</span> : null}
                    </td>
                    <td className={td}>{r.contract_no}</td>
                    <td className={td} title={r.jobs?.length > 1 ? r.job_no : undefined}>
                      {r.jobs?.length > 1 ? t("issue.all_jobs", { n: r.jobs.length }) : r.job_no}
                    </td>
                    <td className={td}>{r.head === "ACC" ? r.item : t(`heads.${r.head}`)}</td>
                    <td className={td}>{r.supplier}</td>
                    <td className={td}>{r.ref_no}</td>
                    <td className={`${td} text-right tabular-nums`}>{money(r.usd)}</td>
                    <td className={`${td} whitespace-nowrap text-foreground-muted`}>{r.by}</td>
                    {canCancel ? (
                      <td className={`${td} text-center`}>
                        {first && !r.cancelled ? (
                          <button type="button" className="text-[11px] font-semibold text-danger hover:underline" onClick={() => onCancel(r.issue_no)}>
                            {t("issue.cancel")}
                          </button>
                        ) : r.cancelled && first ? (
                          <span className="text-[11px] no-underline">{t("issue.cancelled")}</span>
                        ) : null}
                      </td>
                    ) : null}
                  </tr>
                );
              })}
            </tbody>
            <tfoot>
              <tr className="bg-[#eef2f7] font-semibold">
                <td className={`${td} text-right`} colSpan={7}>
                  {t("issue.total")}
                </td>
                <td className={`${td} text-right tabular-nums`}>{money(total)}</td>
                <td className={td} colSpan={canCancel ? 2 : 1}>
                  {footer}
                </td>
              </tr>
            </tfoot>
          </table>
        </div>
      )}
    </section>
  );
}

export { IssueScreen, IssueRows };
