"use client";

import { useState, useTransition } from "react";
import { BadgeCheck, Gauge, Image as ImageIcon, Plus, X } from "lucide-react";
import { RecordsGrid } from "@/components/erp/records-grid";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { meterChanges, meterChangeSave, meterChangeStep } from "@/app/(app)/transport/[screen]/actions";
import { PhotoInput } from "./photo-input";
import { localNow, when } from "./shared";

const TONES = { PENDING: "warning", APPROVED: "success", REJECTED: "danger" };
const km = (v) => (v === null || v === undefined || v === "" ? "—" : Number(v).toLocaleString("en-US"));

/**
 * Transport → Fleet → Odometer Changes (AnnotechERP 39, plan §9 #7). When a
 * vehicle's meter is replaced its reading starts low, and every km check
 * would refuse it. The old meter's last reading and the new one's first are
 * written with the reason (and a photo of the new meter); once approved the
 * vehicle reads from the new meter, and its service plans and tyres keep
 * their km to go.
 *
 * @param {{ initial: object[], vehicles: object[], canManage: boolean, canApprove: boolean }} props
 */
function MeterChanges({ initial, vehicles, canManage, canApprove }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [rows, setRows] = useState(initial);
  const [form, setForm] = useState(null);
  const [deciding, setDeciding] = useState(null);
  const [photo, setPhoto] = useState(null);
  const [busy, startTransition] = useTransition();
  const fail = (r) => toast.add({ title: Object.values(r.errors ?? {})[0]?.[0] ?? r.message, type: "danger" });
  const statuses = Object.fromEntries(Object.keys(TONES).map((s) => [s, t(`meter.status.${s}`)]));
  const vehicle = form ? vehicles.find((v) => v.id === form.vehicle_id) : null;

  const run = (fn, done) =>
    startTransition(async () => {
      const r = await fn();
      if (r.status !== "ok") return fail(r);
      done?.(r);
      const list = await meterChanges();
      if (list.status === "ok") setRows(list.data);
    });

  return (
    <>
      <RecordsGrid
        exportName="transport-meter-changes"
        rows={rows.map((r) => ({ ...r, changed_label: when(r.changed_at), step: r.new_start_km - r.old_end_km }))}
        header={{
          title: t("meter.title", { count: rows.length }),
          exportLabel: t("bill.excel"),
          searchLabel: t("bill.filters"),
          pick: { key: "status", label: t("f.status"), all: t("all"), options: Object.keys(TONES).map((s) => ({ value: s, label: statuses[s] })) },
          action: canManage ? (
            <Button variant="primary" onClick={() => setForm({ vehicle_id: "", changed_at: localNow(), old_end_km: "", new_start_km: "", reason: "", photo_id: null })}>
              <Plus /> {t("meter.new")}
            </Button>
          ) : null,
        }}
        emptyText={t("meter.empty")}
        columns={[
          { key: "reg_no", label: t("f.reg_no"), type: "mono" },
          { key: "vehicle", label: t("f.vehicle") },
          { key: "changed_label", label: t("meter.f.changed_at") },
          { key: "old_end_km", label: t("meter.f.old_end_km"), type: "number", grouping: true },
          { key: "new_start_km", label: t("meter.f.new_start_km"), type: "number", grouping: true },
          { key: "reason", label: t("meter.f.reason") },
          { key: "requested_by", label: t("meter.f.requested_by") },
          { key: "status", label: t("f.status"), type: "badge", labels: statuses, tones: TONES },
          { key: "decided_by", label: t("meter.f.decided_by") },
        ]}
        view={{
          label: t("view"),
          title: t("screens.meter-changes"),
          titleKey: "reg_no",
          fields: [
            { key: "reg_no", label: t("f.reg_no") },
            { key: "vehicle", label: t("f.vehicle") },
            { key: "changed_label", label: t("meter.f.changed_at") },
            { key: "status", label: t("f.status"), type: "badge", labels: statuses, tones: TONES },
            { key: "old_end_km", label: t("meter.f.old_end_km"), type: "number", grouping: true },
            { key: "new_start_km", label: t("meter.f.new_start_km"), type: "number", grouping: true },
            { key: "reason", label: t("meter.f.reason"), span: 2 },
            { key: "requested_by", label: t("meter.f.requested_by") },
            { key: "decided_by", label: t("meter.f.decided_by") },
            { key: "decision_note", label: t("meter.f.decision_note"), span: 2 },
          ],
        }}
        rowActions={[
          { key: "photo", label: t("meter.photo"), icon: <ImageIcon className="size-4" />, onClick: (r) => setPhoto(r), disabled: (r) => !r.photo_id },
          ...(canApprove ? [{ key: "decide", label: t("meter.decide"), icon: <BadgeCheck className="size-4" />, onClick: (r) => setDeciding({ row: r, note: "" }), disabled: (r) => r.status !== "PENDING" }] : []),
        ]}
      />

      {form ? (
        <Modal open onOpenChange={(n) => !n && setForm(null)} title={t("meter.new")} description={t("meter.new_hint")}>
          <div className="flex flex-col gap-3">
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("f.vehicle")} *
              <Select
                value={form.vehicle_id}
                onValueChange={(v) => setForm((f) => ({ ...f, vehicle_id: v, old_end_km: vehicles.find((x) => x.id === v)?.odometer_km ?? "" }))}
                options={vehicles.map((v) => ({ value: v.id, label: `${v.reg_no} — ${v.name}` }))}
                placeholder={t("trip.pick_vehicle")}
              />
              {vehicle ? <span className="text-xs font-normal text-foreground-muted">{t("meter.reading_now", { km: km(vehicle.odometer_km) })}</span> : null}
            </label>
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("meter.f.changed_at")} *
              <Input type="datetime-local" value={form.changed_at} onChange={(e) => setForm((f) => ({ ...f, changed_at: e.target.value }))} />
            </label>
            <div className="grid gap-3 sm:grid-cols-2">
              <label className="flex flex-col gap-1.5 text-sm font-semibold">
                {t("meter.f.old_end_km")} *
                <Input type="number" value={form.old_end_km} onChange={(e) => setForm((f) => ({ ...f, old_end_km: e.target.value }))} />
              </label>
              <label className="flex flex-col gap-1.5 text-sm font-semibold">
                {t("meter.f.new_start_km")} *
                <Input type="number" value={form.new_start_km} onChange={(e) => setForm((f) => ({ ...f, new_start_km: e.target.value }))} />
              </label>
            </div>
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("meter.f.reason")} *
              <Textarea rows={2} value={form.reason} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} placeholder={t("meter.reason_hint")} />
            </label>
            <PhotoInput label={t("meter.f.photo")} value={form.photo_id} onChange={(id) => setForm((f) => ({ ...f, photo_id: id }))} required={false} hint={t("meter.photo_hint")} />
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setForm(null)}>
                {t("bill.close")}
              </Button>
              <Button
                onClick={() => run(() => meterChangeSave(form), () => (toast.add({ title: t("meter.saved"), type: "success" }), setForm(null)))}
                disabled={busy || !form.vehicle_id || form.old_end_km === "" || form.new_start_km === "" || !form.reason.trim()}
              >
                <Gauge /> {t("meter.submit")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}

      {deciding ? (
        <Modal open onOpenChange={(n) => !n && setDeciding(null)} title={t("meter.decide_title", { reg: deciding.row.reg_no })}>
          <div className="flex flex-col gap-3 text-sm">
            <p>
              {t("meter.decide_line", { old: km(deciding.row.old_end_km), new: km(deciding.row.new_start_km), at: when(deciding.row.changed_at) })}
            </p>
            <p className="rounded-md bg-info-subtle px-3 py-2 text-info">{t("meter.decide_hint")}</p>
            <p className="text-foreground-muted">{deciding.row.reason}</p>
            <label className="flex flex-col gap-1.5 font-semibold">
              {t("meter.f.decision_note")}
              <Textarea rows={2} value={deciding.note} onChange={(e) => setDeciding((d) => ({ ...d, note: e.target.value }))} placeholder={t("meter.note_hint")} />
            </label>
            <div className="flex justify-end gap-2">
              <Button
                variant="danger"
                disabled={busy || !deciding.note.trim()}
                onClick={() => run(() => meterChangeStep(deciding.row.id, "reject", { note: deciding.note }), () => setDeciding(null))}
              >
                <X /> {t("meter.reject")}
              </Button>
              <Button disabled={busy} onClick={() => run(() => meterChangeStep(deciding.row.id, "approve"), () => (toast.add({ title: t("meter.approved"), type: "success" }), setDeciding(null)))}>
                <BadgeCheck /> {t("meter.approve")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}

      {photo ? (
        <Modal open onOpenChange={(n) => !n && setPhoto(null)} title={`${photo.reg_no} — ${t("meter.photo")}`} className="max-w-2xl">
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src={`/api/files/${photo.photo_id}/download`} alt="" className="max-h-[70vh] w-full rounded object-contain" />
        </Modal>
      ) : null}
    </>
  );
}

export { MeterChanges };
