"use client";

import { useState } from "react";
import { Ban, Printer, Send, Truck } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Modal } from "@/components/ui/modal";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { useToastManager } from "@/components/ui/toast";
import { printDocument } from "@/lib/print-document";
import { useQt, useRun, useFilters, num, day, stamp, Panel, Table, Field, FilterCard, Kpi, Notice } from "./common";

/*
 * Quality Tally → Cutting → Cutting Challan (user, 2026-11-28: "কাটিং ওয়ায়েজ
 * কোয়ান্টিটি ফুল ফিল এন্টি করে চালান করতে হবে, তারপর সুইং শুরু করতে পারবে").
 * Jobs ready to send (every part passed, a rejected one replaced; the order
 * bundled in full) are sent to sewing on a challan; jobs still at cutting say
 * why not yet; the challans made print and, before sewing starts, cancel.
 */

function CutChallan({ data, query, canManage, act }) {
  const p = useQt();
  const toast = useToastManager();
  const { apply, pending: filtering } = useFilters(query);
  const { run, pending } = useRun();
  const [search, setSearch] = useState(query.search ?? "");
  const [making, setMaking] = useState(null);
  const [cancelling, setCancelling] = useState(null);
  const c = (k, params) => p(`challan.${k}`, params);

  const print = async (no) => {
    const res = await act("challan", no);
    if (res?.status !== "success") {
      toast.add({ title: res?.message ?? p("error"), type: "danger" });
      return;
    }
    const d = res.data;
    printDocument({
      title: c("print_title"),
      docNo: d.challan_no,
      meta: [
        [c("date"), day(d.challan_date)],
        [c("job"), d.job_no],
        [c("buyer"), d.buyer],
        [c("style"), [d.style, d.color].filter(Boolean).join(" · ")],
        ["PO", d.po_no ?? "—"],
        [c("order_qty"), num(d.order_qty)],
        [c("line"), d.line ?? c("any_line")],
        [c("by"), d.by ?? "—"],
      ],
      metaColumns: 4,
      sections: [
        {
          columns: [
            { label: "#", align: "right", width: "6%" },
            { label: c("bundle") },
            { label: c("size") },
            { label: c("panel") },
            { label: c("serial") },
            { label: c("cutting_no") },
            { label: c("qty"), align: "right" },
          ],
          rows: d.rows.map((r, i) => [i + 1, r.bundle_no, r.size || "—", r.panel ?? c("whole"), r.serial ?? "—", r.cutting_no ?? "—", num(r.qty)]),
          foot: [["", c("total"), "", "", "", `${num(d.bundles)} ${c("bundles").toLowerCase()}`, num(d.qty)]],
        },
      ],
      notes: d.remarks ? [d.remarks] : [],
      signatures: [c("issued_by"), c("received_by")],
    });
  };

  const readyCols = [
    { key: "job", label: c("job"), render: (r) => <JobCell r={r} /> },
    { key: "order_qty", label: c("order_qty"), align: "right", render: (r) => num(r.order_qty) },
    { key: "bundled", label: c("bundled"), align: "right", render: (r) => <span className="font-semibold text-success">{num(r.bundled)}</span> },
    { key: "bundles", label: c("bundles"), align: "right", render: (r) => num(r.bundles) },
    {
      key: "act",
      label: "",
      render: (r) =>
        canManage ? (
          <Button size="sm" onClick={() => setMaking({ ...r, challan_date: data.today, remarks: "" })}>
            <Send /> {c("make")}
          </Button>
        ) : null,
    },
  ];

  const waitingCols = [
    { key: "job", label: c("job"), render: (r) => <JobCell r={r} /> },
    {
      key: "bundles_done",
      label: c("bundles_done"),
      render: (r) => (
        <div className="min-w-36">
          <div className="text-xs tabular-nums">
            {num(r.bundles_done)} / {num(r.bundles)}
          </div>
          <div className="mt-1 h-1.5 overflow-hidden rounded-full bg-surface-muted">
            <div className="h-full rounded-full bg-info" style={{ width: `${r.bundles ? (r.bundles_done / r.bundles) * 100 : 0}%` }} />
          </div>
        </div>
      ),
    },
    {
      key: "bundled",
      label: c("bundled"),
      align: "right",
      render: (r) => (
        <span className={r.bundled >= r.order_qty ? "text-success" : "text-warning"}>
          {num(r.bundled)} / {num(r.order_qty)}
        </span>
      ),
    },
    { key: "why", label: "", render: (r) => <span className="block max-w-md text-xs whitespace-normal text-foreground-muted">{r.why}</span> },
  ];

  const madeCols = [
    { key: "challan_no", label: c("no"), render: (r) => <b className="whitespace-nowrap">{r.challan_no}</b> },
    { key: "challan_date", label: c("date"), render: (r) => <span className="whitespace-nowrap">{day(r.challan_date)}</span> },
    { key: "job", label: c("job"), render: (r) => <JobCell r={r} /> },
    { key: "qty", label: c("qty"), align: "right", render: (r) => <b>{num(r.qty)}</b> },
    { key: "bundles", label: c("bundles"), align: "right", render: (r) => num(r.bundles) },
    { key: "line", label: c("line"), render: (r) => r.line ?? <span className="text-xs text-foreground-muted">{c("any_line")}</span> },
    {
      key: "by",
      label: c("by"),
      render: (r) => (
        <>
          {r.by ?? "—"}
          <div className="text-xs text-foreground-muted">{stamp(r.at)}</div>
        </>
      ),
    },
    {
      key: "act",
      label: "",
      render: (r) => (
        <div className="flex gap-1.5">
          <Button size="sm" variant="outline" onClick={() => print(r.challan_no)}>
            <Printer /> {c("print")}
          </Button>
          {canManage && r.cancellable ? (
            <Button size="sm" variant="outline" className="text-danger" onClick={() => setCancelling(r)}>
              <Ban /> {c("cancel")}
            </Button>
          ) : null}
        </div>
      ),
    },
  ];

  return (
    <div className="flex flex-col gap-4">
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Kpi label={c("ready")} value={num(data.ready.length)} tone="success" />
        <Kpi label={c("waiting")} value={num(data.waiting.length)} tone="warning" />
        <Kpi label={c("made")} value={num(data.challans.length)} tone="brand" />
      </div>

      <Panel title={c("ready")} subtitle={c("ready_hint")} icon={Send}>
        <Table columns={readyCols} rows={data.ready} rowKey={(r) => r.job_id} empty={c("empty_ready")} />
      </Panel>

      <Panel title={c("waiting")} subtitle={c("waiting_hint")} icon={Truck}>
        <Table columns={waitingCols} rows={data.waiting} rowKey={(r) => r.job_id} empty={c("empty_waiting")} />
      </Panel>

      <FilterCard onApply={() => apply({ search })} pending={filtering} applyLabel={p("apply")}>
        <Field label={c("search")} className="md:col-span-2">
          <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder={c("search")} />
        </Field>
      </FilterCard>

      <Panel title={c("made")} icon={Printer}>
        <Table columns={madeCols} rows={data.challans} empty={c("empty_made")} />
      </Panel>

      {making ? (
        <Modal
          open
          onOpenChange={() => setMaking(null)}
          title={c("make_title", { job: making.job_no })}
          footer={
            <>
              <Button variant="outline" onClick={() => setMaking(null)}>
                {p("btn.close")}
              </Button>
              <Button
                loading={pending}
                onClick={() =>
                  run(
                    () => act("makeChallan", { job_id: making.job_id, challan_date: making.challan_date, remarks: making.remarks || null }),
                    (d) => c("made_toast", { no: d?.challan_no ?? "" }),
                    (res) => res.status === "success" && setMaking(null),
                  )
                }
              >
                <Send /> {c("make")}
              </Button>
            </>
          }
        >
          <div className="flex flex-col gap-4">
            <Notice tone="info">{c("make_hint", { qty: num(making.bundled), bundles: num(making.bundles) })}</Notice>
            <Field label={c("date")} required>
              <Input type="date" value={making.challan_date} onChange={(e) => setMaking({ ...making, challan_date: e.target.value })} />
            </Field>
            <Field label={c("remarks")}>
              <Input value={making.remarks} maxLength={255} onChange={(e) => setMaking({ ...making, remarks: e.target.value })} />
            </Field>
          </div>
        </Modal>
      ) : null}

      <ConfirmDialog
        open={cancelling !== null}
        onOpenChange={(o) => !o && setCancelling(null)}
        title={cancelling ? c("cancel_title", { no: cancelling.challan_no }) : ""}
        description={c("cancel_body")}
        confirmLabel={c("cancel")}
        cancelLabel={p("btn.close")}
        loading={pending}
        onConfirm={() => run(() => act("cancelChallan", cancelling.id), c("cancelled_toast"), () => setCancelling(null))}
      />
    </div>
  );
}

function JobCell({ r }) {
  return (
    <>
      <b>{r.job_no}</b>
      <div className="text-xs text-foreground-muted">{[r.buyer, r.style, r.color, r.po_no ? `PO ${r.po_no}` : null].filter(Boolean).join(" · ")}</div>
    </>
  );
}

export { CutChallan };
