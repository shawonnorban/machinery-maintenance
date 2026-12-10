"use client";

import { useState, useTransition } from "react";
import { Ban, Filter, Loader2, X } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Modal } from "@/components/ui/modal";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { IssueRows } from "./issue-screen";

/*
 * Post-Budget → Issue Log (AnnotechERP 41, step 3): every issue line — date,
 * issue no, contract, job, head or item, supplier, PI / WO, USD, who — by
 * date, contract, head, source or any text; the cancelled ones on asking.
 * Filters work in the page (no reload).
 */

const HEADS = ["YARN", "WOVEN", "KNIT", "DYE", "AOP", "EMB", "ACC", "CM"];
const EMPTY = { from: "", to: "", contract: "", head: "", q: "", status: "live", source: "" };

function IssueLog({ initial, act }) {
  const t = useT("postbudget");
  const toast = useToastManager();
  const [f, setF] = useState(EMPTY);
  const [data, setData] = useState(initial);
  const [cancelOf, setCancelOf] = useState(null);
  const [reason, setReason] = useState("");
  const [pending, start] = useTransition();

  const run = (filters) =>
    start(async () => {
      const qs = new URLSearchParams(Object.entries(filters).filter(([, v]) => v !== "")).toString();
      const res = await act("issueLog", qs);
      if (res?.status === "success") setData(res.data);
      else toast.add({ title: res?.message ?? t("issue.error"), type: "danger" });
    });
  const cancel = () =>
    start(async () => {
      const res = await act("cancelIssue", cancelOf, reason.trim());
      if (res?.status === "success") {
        toast.add({ title: t("issue.cancel_done", { no: cancelOf }), type: "success" });
        setCancelOf(null);
        setReason("");
        run(f);
      } else toast.add({ title: Object.values(res?.errors ?? {})[0]?.[0] ?? res?.message ?? t("issue.error"), type: "danger" });
    });

  const set = (k) => (e) => setF((x) => ({ ...x, [k]: e.target.value }));
  const input = "h-8 rounded border border-border-strong bg-surface px-2 text-[12px]";

  return (
    <div className="flex flex-col gap-3 text-[12px]">
      <section className="rounded-lg border border-border bg-surface p-3">
        <div className="flex flex-wrap items-end gap-3">
          <label className="flex flex-col gap-1">
            <span className="font-semibold">{t("issue.from")}</span>
            <input type="date" className={input} value={f.from} onChange={set("from")} />
          </label>
          <label className="flex flex-col gap-1">
            <span className="font-semibold">{t("issue.to")}</span>
            <input type="date" className={input} value={f.to} onChange={set("to")} />
          </label>
          <label className="flex flex-col gap-1">
            <span className="font-semibold">{t("issue.contract")}</span>
            <input className={`${input} w-44`} value={f.contract} onChange={set("contract")} />
          </label>
          <label className="flex flex-col gap-1">
            <span className="font-semibold">{t("issue.f.item")}</span>
            <select className={input} value={f.head} onChange={set("head")}>
              <option value="">{t("issue.all_heads")}</option>
              {HEADS.map((h) => (
                <option key={h} value={h}>
                  {t(`heads.${h}`)}
                </option>
              ))}
            </select>
          </label>
          <label className="flex flex-col gap-1">
            <span className="font-semibold">{t("issue.source")}</span>
            <select className={input} value={f.source} onChange={set("source")}>
              <option value="">{t("issue.all")}</option>
              <option value="MANUAL">{t("issue.sources.MANUAL")}</option>
              <option value="IMPORT">{t("issue.sources.IMPORT")}</option>
            </select>
          </label>
          <label className="flex flex-col gap-1">
            <span className="font-semibold">{t("issue.status")}</span>
            <select className={input} value={f.status} onChange={set("status")}>
              <option value="live">{t("issue.live")}</option>
              <option value="cancelled">{t("issue.cancelled")}</option>
              <option value="all">{t("issue.all")}</option>
            </select>
          </label>
          <label className="flex min-w-64 flex-1 flex-col gap-1">
            <span className="font-semibold">&nbsp;</span>
            <input className={input} value={f.q} onChange={set("q")} placeholder={t("issue.search")} aria-label={t("issue.search")} onKeyDown={(e) => e.key === "Enter" && run(f)} />
          </label>
          <Button type="button" size="sm" onClick={() => run(f)} disabled={pending}>
            {pending ? <Loader2 className="animate-spin" /> : <Filter />} {t("issue.apply")}
          </Button>
          <Button
            type="button"
            size="sm"
            variant="outline"
            onClick={() => {
              setF(EMPTY);
              run(EMPTY);
            }}
          >
            <X /> {t("issue.reset")}
          </Button>
        </div>
      </section>

      <IssueRows title={t("issue.log_title")} rows={data.rows} canCancel={data.can_cancel} onCancel={setCancelOf} t={t} />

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

export { IssueLog };
