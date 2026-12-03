"use client";

import { useState, useTransition } from "react";
import { Ban, CarFront, XCircle } from "lucide-react";
import { RecordsGrid } from "@/components/erp/records-grid";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { cancelRequest, rejectRequest, requestsList } from "@/app/(app)/transport/[screen]/actions";
import { AssignDialog } from "./assign-dialog";
import { REQUEST_TONES, when } from "./shared";

const STATUSES = ["PENDING", "ASSIGNED", "IN_PROGRESS", "COMPLETED", "REJECTED", "CANCELLED", "NO_SHOW"];

/**
 * Transport → My Requests and Requests (AnnotechERP 39, step 2). One board,
 * two readers: the requester sees his own requests, their vehicle, driver and
 * phone once given, and may cancel one before the trip starts; the Transport
 * admin (user, 2026-12-02: requests come straight to him) sees every request,
 * waiting ones first, and gives a vehicle and a driver (several of the same
 * day and place as one trip), refuses with a reason, or cancels. View opens a
 * request read only.
 *
 * @param {{ admin?: boolean, initial: object[], options?: {vehicles: object[], drivers: object[]} }} props
 */
function RequestsBoard({ admin = false, canApprove = false, initial, options }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [rows, setRows] = useState(initial);
  const [assigning, setAssigning] = useState(null); // {request, also: [request nos ticked with it]}
  const [ticked, setTicked] = useState(() => new Set());
  const [asking, setAsking] = useState(null); // {row, kind: "cancel"|"reject"}
  const [reason, setReason] = useState("");
  const [pending, startTransition] = useTransition();
  const status = Object.fromEntries(STATUSES.map((s) => [s, t(`req.status.${s}`)]));

  function reload() {
    startTransition(async () => {
      const result = await requestsList(admin ? "all" : "mine", {});
      if (result.status === "ok") setRows(result.data);
    });
  }

  // Several waiting requests ticked, one vehicle for them all (user, 2026-12-03) — one day's only, as one trip.
  function giveTicked() {
    const chosen = rows.filter((r) => ticked.has(r.request_no) && r.status === "PENDING").sort((a, b) => a.depart_at.localeCompare(b.depart_at));
    if (chosen.length === 0) return;
    if (new Set(chosen.map((r) => r.depart_day)).size > 1) {
      toast.add({ title: t("req.one_day_only"), type: "danger" });
      return;
    }
    setAssigning({ request: chosen[0], also: chosen.slice(1).map((r) => r.request_no) });
  }

  function decide() {
    const { row, kind } = asking;
    startTransition(async () => {
      const result = kind === "reject" ? await rejectRequest(row.request_no, reason) : await cancelRequest(row.request_no, reason);
      if (result.status !== "ok") {
        toast.add({ title: result.errors?.reason?.[0] ?? result.message, type: "danger" });
        return;
      }
      toast.add({ title: t(kind === "reject" ? "req.rejected" : "req.cancelled", { no: row.request_no }), type: "success" });
      setAsking(null);
      setReason("");
      reload();
    });
  }

  const waiting = rows.filter((r) => r.status === "PENDING");
  const tickedWaiting = waiting.filter((r) => ticked.has(r.request_no)).length;
  const columns = [
    { key: "request_no", label: t("req.f.request_no"), type: "mono" },
    ...(admin ? [{ key: "requested_by", label: t("req.f.requested_by") }] : []),
    { key: "from", label: t("req.f.pickup") },
    { key: "to", label: t("req.f.to_short") },
    { key: "depart_label", label: t("req.f.depart_at") },
    { key: "return_label", label: t("req.f.return_at") },
    { key: "passengers", label: t("req.f.passengers"), type: "number" },
    { key: "status", label: t("f.status"), type: "badge", labels: status, tones: REQUEST_TONES },
    { key: "reg_no", label: t("f.vehicle"), type: "mono" },
    { key: "driver_label", label: t("f.driver") },
  ];
  const shown = rows.map((r) => ({
    ...r,
    depart_label: when(r.depart_at),
    return_label: when(r.return_at),
    driver_label: r.driver ? `${r.driver}${r.driver_phone ? ` · ${r.driver_phone}` : ""}` : "",
  }));
  const open = (r) => ["PENDING", "ASSIGNED"].includes(r.status);
  // Giving a vehicle, refusing or cancelling is the trip approver's (2026-12-03: HR Head), not every Transport entry.
  const rowActions = admin && canApprove
    ? [
        { key: "assign", label: t("req.give_vehicle"), icon: <CarFront className="size-4" />, onClick: (r) => setAssigning({ request: r, also: [] }), disabled: (r) => r.status !== "PENDING" },
        { key: "reject", label: t("req.reject"), icon: <XCircle className="size-4" />, onClick: (r) => setAsking({ row: r, kind: "reject" }), disabled: (r) => r.status !== "PENDING" },
        { key: "cancel", label: t("req.cancel"), icon: <Ban className="size-4" />, onClick: (r) => setAsking({ row: r, kind: "cancel" }), disabled: (r) => r.status !== "ASSIGNED" },
      ]
    : admin
      ? []
      : [{ key: "cancel", label: t("req.cancel"), icon: <Ban className="size-4" />, onClick: (r) => setAsking({ row: r, kind: "cancel" }), disabled: (r) => !open(r) }];

  return (
    <div className="flex flex-col gap-4" aria-busy={pending || undefined}>
      {admin ? (
        <div className="grid gap-3 sm:grid-cols-4">
          {["PENDING", "ASSIGNED", "IN_PROGRESS", "COMPLETED"].map((s) => (
            <div key={s} className="rounded-lg border border-border bg-surface px-4 py-3">
              <p className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{status[s]}</p>
              <p className="mt-1 text-xl font-semibold tabular-nums">{rows.filter((r) => r.status === s).length}</p>
            </div>
          ))}
        </div>
      ) : null}
      <RecordsGrid
        exportName={admin ? "transport-requests" : "my-transport-requests"}
        rows={shown}
        header={{
          title: t(admin ? "req.title_all" : "req.title_mine", { count: rows.length }),
          exportLabel: t("bill.excel"),
          searchLabel: t("bill.filters"),
          pick: { key: "status", label: t("f.status"), all: t("all"), options: STATUSES.map((s) => ({ value: s, label: status[s] })) },
          action: admin && canApprove ? (
            <Button size="sm" onClick={giveTicked} disabled={tickedWaiting === 0}>
              <CarFront className="size-4" />
              {t("req.give_ticked", { n: tickedWaiting })}
            </Button>
          ) : null,
        }}
        rowKey="request_no"
        select={admin && canApprove ? { keys: ticked, onChange: setTicked, can: (r) => r.status === "PENDING", allLabel: t("req.tick_all"), rowLabel: t("req.tick") } : undefined}
        emptyText={t(admin ? "req.empty_all" : "req.empty_mine")}
        columns={columns}
        rowActions={rowActions}
        view={{
          label: t("view"),
          title: t("req.one"),
          titleKey: "request_no",
          fields: [
            ...columns,
            { key: "contact_phone", label: t("req.f.contact_phone") },
            { key: "trip_kind", label: t("req.f.trip_kind"), type: "badge", labels: { ONE_WAY: t("req.kind.ONE_WAY"), ROUND: t("req.kind.ROUND") } },
            { key: "trip_no", label: t("trip.f.trip_no"), type: "mono" },
            { key: "passenger_names", label: t("req.f.passenger_names"), type: "list", span: 2 },
            { key: "purpose", label: t("req.f.purpose"), span: 2 },
            { key: "remarks", label: t("f.remarks"), span: 2 },
            { key: "reason", label: t("req.f.reason"), span: 2 },
          ],
        }}
      />

      {assigning ? (
        <AssignDialog
          request={assigning.request}
          also={assigning.also}
          pending={waiting}
          options={options}
          onClose={() => setAssigning(null)}
          onDone={() => {
            setAssigning(null);
            setTicked(new Set());
            reload();
          }}
        />
      ) : null}

      <Modal
        open={asking !== null}
        onOpenChange={(next) => !next && setAsking(null)}
        title={asking ? t(asking.kind === "reject" ? "req.reject_title" : "req.cancel_title", { no: asking.row.request_no }) : ""}
      >
        <div className="flex flex-col gap-3">
          <label className="flex flex-col gap-1.5 text-sm font-semibold">
            {t("req.f.reason")}
            {asking?.kind === "reject" ? " *" : ""}
            <Textarea rows={3} value={reason} onChange={(e) => setReason(e.target.value)} />
          </label>
          <div className="flex justify-end gap-2">
            <Button variant="outline" onClick={() => setAsking(null)}>
              {t("bill.close")}
            </Button>
            <Button variant={asking?.kind === "reject" ? "danger" : "primary"} onClick={decide} disabled={pending || (asking?.kind === "reject" && !reason.trim())}>
              {asking ? t(asking.kind === "reject" ? "req.reject" : "req.cancel") : ""}
            </Button>
          </div>
        </div>
      </Modal>
    </div>
  );
}

export { RequestsBoard };
