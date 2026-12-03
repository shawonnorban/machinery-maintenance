"use client";

import { useEffect, useState, useTransition } from "react";
import { Ban, CheckCircle2, Circle, Pencil, Printer, Undo2 } from "lucide-react";
import { cn } from "@/lib/utils";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import { DatePicker } from "@/components/ui/date-picker";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { printDocument } from "@/lib/print-document";
import { clock12 } from "@/lib/clock";
import { CorrectionLog } from "./corrections";
import { billPostingHistory, billPostingShow, billPostingUndo, billPostings, billsPost } from "@/app/(app)/transport/[screen]/actions";

const money = (value) => Number(value ?? 0).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const MON = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
const day = (iso) => (iso ? `${iso.slice(8, 10)}-${MON[Number(iso.slice(5, 7)) - 1]}-${iso.slice(2, 4)}` : "—");
const today = () => new Date(Date.now() + 6 * 3600000).toISOString().slice(0, 10);

/**
 * A bill's posting (user, 2026-12-03: posting a bill is handing it to
 * Accounts; Transport's work on it ends there): Not posted, or Posted — its
 * day and posting list. Pressing it opens the bill's history.
 */
function PostingPill({ posting, onOpen, center = false }) {
  const t = useT("transport");
  const p = posting ?? { status: "NONE" };
  const posted = p.status === "POSTED";
  const Icon = posted ? CheckCircle2 : Circle;

  return (
    <button type="button" onClick={onOpen} className={cn("flex flex-col gap-1", center ? "items-center text-center" : "w-full items-start text-left")} title={t("post.history")}>
      <span className={cn("inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-xs font-semibold whitespace-nowrap", posted ? "border-success/40 bg-success-subtle text-success" : "border-border bg-surface text-foreground-muted")}>
        <Icon className="size-3.5" />
        {t(`post.status.${posted ? "POSTED" : "NONE"}`)}
      </span>
      {posted ? (
        <span className="text-xs text-foreground-muted">
          {day(p.posted_on)}
          {p.posting_no ? ` · ${p.posting_no}` : ""}
        </span>
      ) : null}
    </button>
  );
}

/** Post the ticked bills: one posting list with its day (for old bills, the day they were posted) and a note. */
function PostingDialog({ bills, onClose, onDone }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [date, setDate] = useState(today());
  const [note, setNote] = useState("");
  const [error, setError] = useState(null);
  const [busy, startTransition] = useTransition();
  const total = bills.reduce((n, b) => n + Number(b.amount || 0), 0);

  function save() {
    setError(null);
    startTransition(async () => {
      const result = await billsPost({ bill_ids: bills.map((b) => b.id), posted_on: date, note: note || undefined });
      if (result.status !== "ok") {
        const first = Object.values(result.errors ?? {})[0]?.[0] ?? result.message;
        setError(first);
        toast.add({ title: first, type: "danger" });
        return;
      }
      toast.add({ title: t("post.posted_done", { no: result.data.posting_no, n: bills.length }), type: "success" });
      onDone(result.data);
    });
  }

  return (
    <Modal open onOpenChange={(next) => !next && onClose()} title={t("post.post_title", { n: bills.length })} description={t("post.post_hint")} className="max-w-2xl">
      <div className="flex flex-col gap-4">
        <div className="max-h-56 overflow-y-auto rounded-md border border-border">
          <table className="w-full text-sm">
            <tbody>
              {bills.map((b) => (
                <tr key={b.id} className="border-b border-border last:border-0">
                  <td className="px-3 py-1.5 font-medium">{b.bill_no}</td>
                  <td className="px-3 py-1.5 text-foreground-muted">{day(b.bill_date)}</td>
                  <td className="px-3 py-1.5 text-foreground-muted">{b.workshop}</td>
                  <td className="px-3 py-1.5 text-right tabular-nums">{money(b.amount)}</td>
                </tr>
              ))}
              <tr className="bg-surface-muted font-semibold">
                <td colSpan={3} className="px-3 py-1.5 text-right">
                  {t("bill.grand_total")}
                </td>
                <td className="px-3 py-1.5 text-right tabular-nums">{money(total)}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <label className="flex max-w-60 flex-col gap-1.5 text-sm font-semibold">
          {t("post.posted_on")} *
          <DatePicker value={date} onChange={(v) => setDate(v ?? "")} aria-label={t("post.posted_on")} />
        </label>
        <label className="flex flex-col gap-1.5 text-sm font-semibold">
          {t("post.note")}
          <Textarea rows={2} value={note} onChange={(e) => setNote(e.target.value)} />
        </label>
        {error ? <p className="text-sm text-danger">{error}</p> : null}
        <div className="flex justify-end gap-2">
          <Button variant="outline" onClick={onClose}>
            {t("bill.close")}
          </Button>
          <Button variant="success" onClick={save} disabled={busy || !date}>
            <CheckCircle2 className="size-4" />
            {t("post.post_btn")}
          </Button>
        </div>
      </div>
    </Modal>
  );
}

/** A bill's posting history, newest first; a posting can be taken back with the reason. */
function HistoryDialog({ bill, can, onClose, onDone, onEdit, onCancel }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [data, setData] = useState(null);
  const [reason, setReason] = useState("");
  const [busy, startTransition] = useTransition();
  const posted = bill.posting?.status === "POSTED";

  useEffect(() => {
    let live = true;
    billPostingHistory(bill.id).then((result) => live && setData(result.status === "ok" ? result.data : { rows: [] }));
    return () => {
      live = false;
    };
  }, [bill.id]);

  function undo() {
    startTransition(async () => {
      const result = await billPostingUndo(bill.id, reason);
      if (result.status !== "ok") {
        toast.add({ title: result.errors?.reason?.[0] ?? result.message, type: "danger" });
        return;
      }
      toast.add({ title: t("post.undone"), type: "success" });
      onDone();
    });
  }

  return (
    <Modal open onOpenChange={(next) => !next && onClose()} title={t("post.history_title", { no: bill.bill_no })} className="max-w-xl">
      <div className="flex flex-col gap-4">
        <PostingPill posting={bill.posting} onOpen={() => {}} />
        <ol className="flex flex-col gap-2">
          {data === null ? <li className="text-sm text-foreground-muted">{t("bill.loading")}</li> : null}
          {(data?.rows ?? []).map((r, i) => (
            <li key={i} className="rounded-md border border-border px-3 py-2 text-sm">
              <p className="font-semibold">
                {t(`post.action.${r.action}`)}
                {r.on_date ? ` · ${day(r.on_date)}` : ""}
                {r.posting_no ? ` · ${r.posting_no}` : ""}
              </p>
              <p className="text-xs text-foreground-muted">
                {r.by ?? "—"} · {r.at ? `${day(r.at)} ${clock12(r.at.slice(11, 16))}` : ""}
                {r.note ? ` — ${r.note}` : ""}
              </p>
            </li>
          ))}
          {data && data.rows.length === 0 ? <li className="text-sm text-foreground-muted">{t("post.no_history")}</li> : null}
        </ol>
        {/* Corrections (2026-12-03): while not posted the bill is corrected or cancelled here, with the reason. */}
        {!posted && can.edit ? (
          <div className="flex flex-wrap justify-end gap-2">
            <Button variant="outline" size="sm" onClick={onEdit}>
              <Pencil className="size-4" />
              {t("fix.edit_bill")}
            </Button>
            <Button variant="outline" size="sm" onClick={onCancel}>
              <Ban className="size-4" />
              {t("fix.cancel_bill")}
            </Button>
          </div>
        ) : null}
        {posted && can.edit ? <p className="text-xs text-foreground-muted">{t("fix.posted_locked")}</p> : null}
        <CorrectionLog entity="BILL" id={bill.id} />
        {posted && can.edit ? (
          <div className="flex flex-col gap-2 rounded-md border border-border bg-surface-muted/50 p-3">
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("post.undo_posted")} — {t("post.reason")} *
              <Textarea rows={2} value={reason} onChange={(e) => setReason(e.target.value)} />
            </label>
            <div className="flex justify-end">
              <Button variant="danger" size="sm" onClick={undo} disabled={busy || !reason.trim()}>
                <Undo2 className="size-4" />
                {t("post.undo_btn")}
              </Button>
            </div>
          </div>
        ) : null}
      </div>
    </Modal>
  );
}

/** The sheet that goes with the bills: each bill, its vehicle and amount, the total, and where Transport and Accounts sign. */
function printPostingSheet(sheet, t) {
  printDocument({
    title: t("post.sheet_title"),
    docNo: sheet.posting_no,
    meta: [
      [t("post.posted_on"), day(sheet.posted_on)],
      [t("post.posted_by"), sheet.by ?? "—"],
      [t("bill.kpi.bills"), sheet.bills.length],
      [t("bill.grand_total"), money(sheet.amount)],
    ],
    metaColumns: 4,
    sections: [
      {
        columns: [
          { label: "#", align: "center", width: "5%" },
          { label: t("bill.car_no"), width: "15%", nowrap: true },
          { label: t("bill.col.bill_no"), width: "17%" },
          { label: t("bill.col.date"), width: "11%", nowrap: true },
          { label: t("bill.col.workshop") },
          { label: t("bill.col.amount"), align: "right", width: "13%" },
        ],
        rows: sheet.bills.map((b, i) => [i + 1, b.reg_no, b.bill_no, day(b.bill_date), b.workshop || "—", money(b.amount)]),
        foot: [["", "", "", "", { v: t("bill.grand_total"), bold: true, align: "right" }, { v: money(sheet.amount), bold: true }]],
      },
    ],
    notes: sheet.note ? [sheet.note] : [],
    signatures: [t("post.sign_transport"), t("post.sign_received")],
  });
}

/** The posting lists, newest first: how many bills and the amount; each printed again. */
function PostingListsDialog({ onClose }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [rows, setRows] = useState(null);

  useEffect(() => {
    let live = true;
    billPostings().then((result) => live && setRows(result.status === "ok" ? result.data : []));
    return () => {
      live = false;
    };
  }, []);

  async function print(no) {
    const result = await billPostingShow(no);
    if (result.status === "ok") printPostingSheet(result.data, t);
    else toast.add({ title: result.message, type: "danger" });
  }

  return (
    <Modal open onOpenChange={(next) => !next && onClose()} title={t("post.lists_title")} className="max-w-3xl">
      <div className="overflow-x-auto rounded-md border border-border">
        <table className="w-full text-sm">
          <thead className="bg-brand text-left text-xs text-brand-foreground uppercase">
            <tr>
              <th className="px-3 py-2">{t("post.posting_no")}</th>
              <th className="px-3 py-2">{t("post.posted_on")}</th>
              <th className="px-3 py-2">{t("post.posted_by")}</th>
              <th className="px-3 py-2 text-right">{t("bill.kpi.bills")}</th>
              <th className="px-3 py-2 text-right">{t("bill.col.amount")}</th>
              <th className="px-3 py-2" />
            </tr>
          </thead>
          <tbody>
            {(rows ?? []).map((r) => (
              <tr key={r.posting_no} className="border-t border-border">
                <td className="px-3 py-2 font-mono font-medium">{r.posting_no}</td>
                <td className="px-3 py-2">{day(r.posted_on)}</td>
                <td className="px-3 py-2 text-foreground-muted">{r.by ?? "—"}</td>
                <td className="px-3 py-2 text-right tabular-nums">{r.bills}</td>
                <td className="px-3 py-2 text-right tabular-nums">{money(r.amount)}</td>
                <td className="px-3 py-2 text-right">
                  <Button variant="outline" size="sm" onClick={() => print(r.posting_no)}>
                    <Printer className="size-4" />
                    {t("bill.print")}
                  </Button>
                </td>
              </tr>
            ))}
            {rows && rows.length === 0 ? (
              <tr>
                <td colSpan={6} className="px-3 py-8 text-center text-foreground-muted">
                  {t("post.no_lists")}
                </td>
              </tr>
            ) : null}
            {rows === null ? (
              <tr>
                <td colSpan={6} className="px-3 py-8 text-center text-foreground-muted">
                  {t("bill.loading")}
                </td>
              </tr>
            ) : null}
          </tbody>
        </table>
      </div>
    </Modal>
  );
}

export { PostingPill, PostingDialog, HistoryDialog, PostingListsDialog, printPostingSheet };
