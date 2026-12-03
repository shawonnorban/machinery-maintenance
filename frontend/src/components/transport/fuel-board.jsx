"use client";

import { useState, useTransition } from "react";
import { Pencil, Plus } from "lucide-react";
import { RecordsGrid } from "@/components/erp/records-grid";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { fuelList, fuelSave } from "@/app/(app)/transport/[screen]/actions";
import { localNow, money, when } from "./shared";

const FUELS = ["OCTANE", "PETROL", "DIESEL", "CNG", "LPG", "ELECTRIC", "HYBRID"];

/** CNG is sold by the cubic metre and charging by the kWh; the rest by the litre. */
const unitOf = (fuel) => (fuel === "CNG" ? "m3" : fuel === "ELECTRIC" ? "kwh" : "litre");

/**
 * Transport → Fuel (AnnotechERP 39, step 3; user, 2026-12-02). A new fill:
 * picking the vehicle brings its own driver (changeable) and its fuel; the
 * quantity and price follow the fuel — litres, cubic metres for CNG, kWh for
 * electric — and the last price paid for that fuel is suggested. The km a
 * unit gave since the vehicle's last fill is worked out and flagged below the
 * vehicle's norm. View shows a fill whole; Edit corrects it.
 *
 * @param {{ initial: object[], options: object, canManage: boolean }} props
 */
function FuelBoard({ initial, options, canManage }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [rows, setRows] = useState(initial);
  const [form, setForm] = useState(null); // {id?, ...fields}
  const [errors, setErrors] = useState({});
  const [busy, startTransition] = useTransition();
  const set = (key, value) => setForm((f) => ({ ...f, [key]: value }));
  const unit = unitOf(form?.fuel_type);

  function pickVehicle(id) {
    const vehicle = options.vehicles.find((v) => v.id === id);
    setForm((f) => {
      const fuel = vehicle?.fuel_type ?? f.fuel_type;
      return {
        ...f,
        vehicle_id: id,
        // The vehicle's own driver and fuel; both may be changed.
        driver_id: vehicle?.driver_id ?? f.driver_id,
        fuel_type: fuel,
        unit_price: (fuel && options.fuel_prices?.[fuel]) || (fuel === f.fuel_type ? f.unit_price : ""),
      };
    });
  }

  function pickFuel(fuel) {
    // Another fuel, another price: its last price, else blank — never the other fuel's.
    setForm((f) => ({ ...f, fuel_type: fuel, unit_price: options.fuel_prices?.[fuel] ?? "" }));
  }

  function save() {
    setErrors({});
    startTransition(async () => {
      const { id, ...payload } = form;
      const result = await fuelSave(id ?? null, payload);
      if (result.status !== "ok") {
        setErrors(result.errors ?? {});
        toast.add({ title: Object.values(result.errors ?? {})[0]?.[0] ?? result.message, type: "danger" });
        return;
      }
      toast.add({ title: t("fuel.saved"), type: "success" });
      setForm(null);
      const list = await fuelList();
      if (list.status === "ok") setRows(list.data);
    });
  }

  const blank = () => ({ vehicle_id: "", driver_id: "", fuel_type: "", filled_at: localNow(), odometer_km: "", litres: "", unit_price: "", station: "", remarks: "" });
  const field = (key, label, input, required = false) => (
    <label className="flex flex-col gap-1.5 text-sm font-semibold">
      {label}
      {required ? " *" : ""}
      {input}
      {errors[key] ? <span className="text-xs font-normal text-danger">{errors[key][0]}</span> : null}
    </label>
  );
  const amount = Number(form?.litres || 0) * Number(form?.unit_price || 0);

  return (
    <div className="flex flex-col gap-4" aria-busy={busy || undefined}>
      <RecordsGrid
        exportName="transport-fuel"
        rows={rows.map((r) => ({ ...r, filled_label: when(r.filled_at), qty_label: `${r.litres} ${t(`fuel.unit.${unitOf(r.fuel_type)}`)}` }))}
        header={{
          title: t("fuel.title", { count: rows.length }),
          exportLabel: t("bill.excel"),
          searchLeft: true,
          searchPlaceholder: t("f.reg_no"),
          check: { key: "low", label: t("fuel.low_only") },
          action: canManage ? (
            <Button onClick={() => setForm(blank())}>
              <Plus /> {t("fuel.new")}
            </Button>
          ) : null,
        }}
        emptyText={t("fuel.empty")}
        columns={[
          { key: "filled_label", label: t("fuel.f.filled_at") },
          { key: "reg_no", label: t("f.reg_no"), type: "mono" },
          { key: "driver", label: t("f.driver") },
          { key: "fuel_type", label: t("f.fuel_type"), type: "badge", labels: Object.fromEntries(FUELS.map((f) => [f, t(`opt.fuel.${f}`)])) },
          { key: "odometer_km", label: t("f.odometer_km"), type: "number", grouping: true },
          { key: "qty_label", label: t("fuel.f.quantity") },
          { key: "unit_price", label: t("fuel.f.price"), type: "number" },
          { key: "amount", label: t("f.amount"), type: "number", format: money },
          { key: "km_since", label: t("fuel.f.km_since"), type: "number", grouping: true },
          { key: "km_per_litre", label: t("fuel.f.km_per_unit"), type: "number" },
          { key: "low", label: t("fuel.f.flag"), type: "badge", labels: { true: t("fuel.low"), false: t("fuel.ok") }, tones: { true: "danger", false: "success" } },
        ]}
        view={{
          label: t("view"),
          title: t("screens.fuel"),
          titleKey: "reg_no",
          fields: [
            { key: "filled_label", label: t("fuel.f.filled_at") },
            { key: "reg_no", label: t("f.reg_no"), type: "mono" },
            { key: "vehicle", label: t("f.vehicle_name") },
            { key: "driver", label: t("f.driver") },
            { key: "fuel_type", label: t("f.fuel_type"), type: "badge", labels: Object.fromEntries(FUELS.map((f) => [f, t(`opt.fuel.${f}`)])) },
            { key: "station", label: t("fuel.f.station") },
            { key: "odometer_km", label: t("f.odometer_km"), type: "number", grouping: true },
            { key: "qty_label", label: t("fuel.f.quantity") },
            { key: "unit_price", label: t("fuel.f.price"), type: "number" },
            { key: "amount", label: t("f.amount"), type: "number", format: money },
            { key: "km_since", label: t("fuel.f.km_since"), type: "number" },
            { key: "km_per_litre", label: t("fuel.f.km_per_unit"), type: "number" },
            { key: "norm", label: t("fuel.f.norm"), type: "number" },
            { key: "remarks", label: t("f.remarks"), span: 2 },
          ],
        }}
        rowActions={
          canManage
            ? [
                {
                  key: "edit",
                  label: t("bill.edit_btn"),
                  icon: <Pencil className="size-4" />,
                  onClick: (r) =>
                    setForm({ id: r.id, vehicle_id: r.vehicle_id, driver_id: r.driver_id ?? "", fuel_type: r.fuel_type ?? "", filled_at: r.filled_at, odometer_km: r.odometer_km, litres: r.litres, unit_price: r.unit_price, station: r.station ?? "", remarks: r.remarks ?? "" }),
                },
              ]
            : []
        }
      />

      {form ? (
        <Modal open onOpenChange={(next) => !next && setForm(null)} title={form.id ? t("fuel.edit") : t("fuel.new")} className="max-w-2xl">
          <div className="flex flex-col gap-3">
            <div className="grid gap-3 sm:grid-cols-2">
              {field("vehicle_id", t("f.vehicle"), <Select value={form.vehicle_id} onValueChange={pickVehicle} options={options.vehicles.map((v) => ({ value: v.id, label: `${v.reg_no} — ${v.name}` }))} placeholder={t("trip.pick_vehicle")} />, true)}
              {field(
                "driver_id",
                t("f.driver"),
                <Select value={form.driver_id} onValueChange={(v) => set("driver_id", v)} options={options.drivers.map((d) => ({ value: d.id, label: `${d.name} (${t(`opt.driver_type.${d.driver_type}`)})` }))} placeholder={t("trip.pick_driver")} />,
              )}
              {field("fuel_type", t("f.fuel_type"), <Select value={form.fuel_type} onValueChange={pickFuel} options={FUELS.map((f) => ({ value: f, label: t(`opt.fuel.${f}`) }))} />)}
              {field("filled_at", t("fuel.f.filled_at"), <Input type="datetime-local" value={form.filled_at} onChange={(e) => set("filled_at", e.target.value)} />, true)}
              {field("odometer_km", t("f.odometer_km"), <Input type="number" value={form.odometer_km} onChange={(e) => set("odometer_km", e.target.value)} />, true)}
              {field("station", t("fuel.f.station"), <Input value={form.station} onChange={(e) => set("station", e.target.value)} />)}
              {field("litres", t(`fuel.qty.${unit}`), <Input type="number" step="0.01" value={form.litres} onChange={(e) => set("litres", e.target.value)} />, true)}
              {field("unit_price", t(`fuel.price.${unit}`), <Input type="number" step="0.01" value={form.unit_price} onChange={(e) => set("unit_price", e.target.value)} />, true)}
            </div>
            {field("remarks", t("f.remarks"), <Textarea rows={2} value={form.remarks} onChange={(e) => set("remarks", e.target.value)} />)}
            <p className="text-sm text-foreground-muted">
              {t("bill.total")}: <strong className="tabular-nums text-foreground">{money(amount)}</strong>
            </p>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setForm(null)}>
                {t("bill.close")}
              </Button>
              <Button onClick={save} disabled={busy || !form.vehicle_id || form.odometer_km === "" || !form.litres || form.unit_price === ""}>
                {t("save")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}
    </div>
  );
}

export { FuelBoard };

