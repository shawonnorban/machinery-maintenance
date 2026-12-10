import { apiFetch } from "@/lib/api-server";
import { RecordsGrid } from "@/components/erp/records-grid";
import { DialogFormButton } from "@/components/erp/dialog-form-button";
import { MaintenanceBills } from "@/components/transport/maintenance-bills";
import { EntryForm } from "@/components/erp/entry-form";
import { RequestsBoard } from "@/components/transport/requests-board";
import { TripsBoard } from "@/components/transport/trips-board";
import { VehicleSchedule } from "@/components/transport/vehicle-schedule";
import { DailyDuty } from "@/components/transport/daily-duty";
import { MaintenanceJobs } from "@/components/transport/maintenance-jobs";
import { RentalBills, DriverPay } from "@/components/transport/monthly-bills";
import { FuelBoard } from "@/components/transport/fuel-board";
import { WorkshopsBoard } from "@/components/transport/workshops-board";
import { AdvancesBoard } from "@/components/transport/advances-board";
import { MeterChanges } from "@/components/transport/meter-changes";
import { DriverPhotosButton } from "@/components/transport/driver-photos";
import { CostReport, FuelReport, DriverReport, DepartmentUsage } from "@/components/transport/reports";
import { TransportDashboard } from "@/components/transport/transport-dashboard";
import * as actions from "./actions";

/*
 * Transport (AnnotechERP 39) step 1. Fleet: Vehicles, Vehicle Papers, Tyres &
 * Batteries, Drivers, Rental Vendors, Rental Contracts and the Maintenance
 * Bills brought over from norbangroup-erp. Setup: Destinations and Driver Pay
 * Settings. Each list is one card with its New dialog and Edit on every row,
 * offered only to whoever may change it; nothing is deleted.
 */

const CATEGORIES = ["SEDAN", "JEEP", "MICROBUS", "PICKUP", "BUS", "TRUCK", "COVERED_VAN", "MOTORCYCLE", "OTHER"];
const FUELS = ["OCTANE", "PETROL", "DIESEL", "CNG", "LPG", "ELECTRIC", "HYBRID"];
const LICENCES = ["LIGHT", "MEDIUM", "HEAVY"];
const FINE_PAYERS = ["COMPANY", "DRIVER", "VENDOR"];
const VEHICLE_STATUSES = ["AVAILABLE", "MAINTENANCE", "INACTIVE", "DISPOSED"];
const PAPERS = ["FITNESS", "TAX_TOKEN", "INSURANCE", "ROUTE_PERMIT", "REGISTRATION"];
const DRIVER_TYPES = ["COMPANY", "RENTAL"];
const BILLING = ["KM", "DAY", "MONTHLY", "TRIP"];

/** Paper, licence, tyre and contract states, coloured as the grid's `tones`. */
const STATE_TONES = {
  EXPIRED: "danger",
  OVERDUE: "danger",
  DUE: "warning",
  OK: "success",
  FITTED: "success",
  RUNNING: "success",
  CURRENT: "success",
  UPCOMING: "info",
  HISTORY: "muted",
  REMOVED: "muted",
  ENDED: "muted",
  INACTIVE: "muted",
  PAST: "muted",
};
const STATUS_TONES = { AVAILABLE: "success", MAINTENANCE: "warning", INACTIVE: "muted", DISPOSED: "muted" };

const opts = (t, group, values) => values.map((v) => ({ value: v, label: t(`opt.${group}.${v}`) }));
const labels = (t, group, values) => Object.fromEntries(values.map((v) => [v, t(`opt.${group}.${v}`)]));
const states = (t) => labels(t, "state", Object.keys(STATE_TONES));

function fleetScreen(config) {
  return async function renderFleet({ t, permissions }) {
    const canManage = permissions.includes(config.manage ?? "transport.manage");
    // Correcting a saved row needs transport.edit (2026-12-03) where adding is transport.manage; setup lists keep their own.
    const canEdit = (config.manage ?? "transport.manage") === "transport.manage" ? permissions.includes("transport.edit") : canManage;
    const [rows, options] = await Promise.all([
      apiFetch(`/erp/${config.resource}`),
      config.options ? apiFetch("/transport/options") : Promise.resolve(null),
    ]);
    const extra = { t, options };
    const fields = config.fields(extra);
    const editFields = config.editFields ? config.editFields(extra) : fields;
    const booleans = config.booleans ?? ["active"];

    return (
      <RecordsGrid
        exportName={config.screen}
        rows={config.decorate ? rows.map((row) => config.decorate(row, extra)) : rows}
        header={{
          title: t(`${config.key}.title`, { count: rows.length }),
          searchLabel: t("bill.filters"),
          ...(config.header ? config.header(extra) : {}),
          action: canManage ? (
            <div key={`actions-${config.screen}`} className="flex flex-wrap gap-2">
              {config.extraAction ? config.extraAction(extra) : null}
              <DialogFormButton
                key={`new-${config.screen}`}
                variant="primary"
                label={t(`${config.key}.new`)}
                title={t(`${config.key}.new`)}
                fields={fields}
                action={actions.createResource.bind(null, config.resource, booleans)}
                submitLabel={t("save")}
              />
            </div>
          ) : null,
        }}
        emptyText={t(`${config.key}.empty`)}
        plain={config.plain ?? false}
        columns={config.columns(extra)}
        view={{
          label: t("view"),
          title: t(`screens.${config.screen}`),
          titleKey: config.titleKey,
          fields: config.view ? config.view(extra) : [...config.columns(extra), { key: "remarks", label: t("f.remarks"), span: 2 }],
        }}
        edit={
          canEdit
            ? {
                fields: editFields,
                columns: 2,
                action: actions.updateResource.bind(null, config.resource, booleans),
                title: t(`${config.key}.edit`),
                submitLabel: t("save"),
              }
            : undefined
        }
      />
    );
  };
}

const active = (t) => ({ name: "active", label: t("f.active"), type: "checkbox", default: true, help: t("f.active_hint") });
const remarks = (t) => ({ name: "remarks", label: t("f.remarks"), type: "textarea" });
const statusCol = (t) => ({ key: "active", label: t("f.status"), type: "status" });

const vehicles = fleetScreen({
  resource: "transport-vehicles",
  screen: "vehicles",
  key: "vehicle",
  titleKey: "reg_no",
  options: true,
  view: ({ t }) => [
    { key: "reg_no", label: t("f.reg_no"), type: "mono" },
    { key: "name", label: t("f.vehicle_name") },
    { key: "category", label: t("f.category"), type: "badge", labels: labels(t, "category", CATEGORIES) },
    { key: "ownership", label: t("f.ownership"), type: "badge", labels: labels(t, "ownership", ["OWN", "RENTAL"]) },
    { key: "vendor", label: t("f.vendor") },
    { key: "driver", label: t("f.own_driver") },
    { key: "factory", label: t("f.factory") },
    { key: "seats", label: t("f.seats"), type: "number" },
    { key: "model_year", label: t("f.model_year") },
    { key: "fuel_type", label: t("f.fuel_type"), type: "badge", labels: labels(t, "fuel", FUELS) },
    { key: "engine_cc", label: t("f.engine_cc"), type: "number", grouping: true },
    { key: "purchase_date", label: t("f.purchase_date"), type: "date" },
    { key: "registration_date", label: t("f.registration_date"), type: "date" },
    { key: "purchase_value", label: t("f.purchase_value"), type: "number", grouping: true },
    { key: "useful_life_years", label: t("f.useful_life_years"), type: "number" },
    { key: "salvage_value", label: t("f.salvage_value"), type: "number", grouping: true },
    { key: "depreciation_year", label: t("f.depreciation_year"), type: "number", grouping: true },
    { key: "odometer_km", label: t("f.odometer_km"), type: "number", grouping: true },
    { key: "licence_class", label: t("f.licence_class"), type: "badge", labels: labels(t, "licence", LICENCES) },
    { key: "fine_payer", label: t("f.fine_payer"), type: "badge", labels: labels(t, "fine_payer", FINE_PAYERS) },
    { key: "assigned_to", label: t("f.assigned_to") },
    { key: "status", label: t("f.status"), type: "badge", labels: labels(t, "vehicle_status", VEHICLE_STATUSES), tones: STATUS_TONES },
    { key: "next_paper", label: t("f.papers"), type: "badge", labels: labels(t, "paper", PAPERS) },
    { key: "next_expiry", label: t("f.next_expiry"), type: "date" },
    { key: "papers_state", label: t("f.state"), type: "badge", labels: states(t), tones: STATE_TONES },
    { key: "bills", label: t("f.bills"), type: "number" },
    { key: "drivers", label: t("f.drivers"), type: "list", span: 2 },
    { key: "disposed_on", label: t("f.disposed_on"), type: "date" },
    { key: "disposal_kind", label: t("f.disposal_kind"), type: "badge", labels: labels(t, "disposal", ["SOLD", "SCRAPPED"]) },
    { key: "disposal_value", label: t("f.disposal_value"), type: "number", grouping: true },
    { key: "disposal_note", label: t("f.disposal_note") },
    { key: "remarks", label: t("f.remarks"), span: 2 },
  ],
  header: ({ t }) => ({ pick: { key: "status", label: t("f.status"), all: t("all"), options: opts(t, "vehicle_status", VEHICLE_STATUSES) } }),
  fields: ({ t, options }) => [
    { name: "reg_no", label: t("f.reg_no"), required: true, placeholder: "DM-GA-11-1234" },
    { name: "name", label: t("f.vehicle_name"), required: true, placeholder: "Toyota Noah" },
    { name: "category", label: t("f.category"), type: "select", required: true, options: opts(t, "category", CATEGORIES) },
    { name: "ownership", label: t("f.ownership"), type: "select", required: true, default: "OWN", options: opts(t, "ownership", ["OWN", "RENTAL"]) },
    {
      name: "vendor_id",
      label: t("f.vendor"),
      type: "select",
      required: true,
      showWhen: { field: "ownership", value: "RENTAL" },
      options: options.vendors.filter((v) => v.active).map((v) => ({ value: v.id, label: v.name })),
    },
    { name: "factory_id", label: t("f.factory"), type: "select", options: options.factories.map((f) => ({ value: f.id, label: `${f.code} — ${f.name}` })) },
    { name: "driver_id", label: t("f.own_driver"), type: "select", options: options.drivers.map((d) => ({ value: d.id, label: `${d.name} (${t(`opt.driver_type.${d.driver_type}`)})` })), help: t("f.own_driver_hint") },
    { name: "seats", label: t("f.seats"), type: "number" },
    { name: "model_year", label: t("f.model_year"), type: "number" },
    { name: "fuel_type", label: t("f.fuel_type"), type: "select", options: opts(t, "fuel", FUELS) },
    { name: "engine_cc", label: t("f.engine_cc"), type: "number" },
    { name: "purchase_date", label: t("f.purchase_date"), type: "date" },
    { name: "registration_date", label: t("f.registration_date"), type: "date" },
    { name: "purchase_value", label: t("f.purchase_value"), type: "number", step: "0.01" },
    { name: "useful_life_years", label: t("f.useful_life_years"), type: "number", help: t("f.useful_life_hint") },
    { name: "salvage_value", label: t("f.salvage_value"), type: "number", step: "0.01" },
    { name: "odometer_km", label: t("f.odometer_km"), type: "number" },
    { name: "km_per_litre_norm", label: t("f.km_per_litre_norm"), type: "number", step: "0.1", help: t("f.km_per_litre_norm_hint") },
    { name: "licence_class", label: t("f.licence_class"), type: "select", options: opts(t, "licence", LICENCES), help: t("f.vehicle_licence_hint") },
    { name: "fine_payer", label: t("f.fine_payer"), type: "select", required: true, default: "COMPANY", options: opts(t, "fine_payer", FINE_PAYERS), help: t("f.fine_payer_hint") },
    {
      name: "assigned_employee_id",
      label: t("f.assigned_to"),
      type: "select",
      options: options.employees.map((e) => ({ value: e.id, label: `${e.code} — ${e.name}${e.designation ? ` (${e.designation})` : ""}` })),
    },
    { name: "status", label: t("f.status"), type: "select", required: true, default: "AVAILABLE", options: opts(t, "vehicle_status", VEHICLE_STATUSES), help: t("f.status_disposed_hint") },
    { name: "disposed_on", label: t("f.disposed_on"), type: "date", required: true, showWhen: { field: "status", value: "DISPOSED" } },
    { name: "disposal_kind", label: t("f.disposal_kind"), type: "select", required: true, showWhen: { field: "status", value: "DISPOSED" }, options: opts(t, "disposal", ["SOLD", "SCRAPPED"]) },
    { name: "disposal_value", label: t("f.disposal_value"), type: "number", step: "0.01", showWhen: { field: "status", value: "DISPOSED" } },
    { name: "disposal_note", label: t("f.disposal_note"), type: "textarea", showWhen: { field: "status", value: "DISPOSED" } },
    remarks(t),
  ],
  columns: ({ t }) => [
    { key: "reg_no", label: t("f.reg_no"), type: "mono" },
    { key: "name", label: t("f.vehicle_name") },
    { key: "category", label: t("f.category"), type: "badge", labels: labels(t, "category", CATEGORIES) },
    { key: "ownership", label: t("f.ownership"), type: "badge", labels: labels(t, "ownership", ["OWN", "RENTAL"]) },
    { key: "factory", label: t("f.factory") },
    { key: "seats", label: t("f.seats"), type: "number" },
    { key: "driver", label: t("f.own_driver") },
    { key: "next_expiry", label: t("f.next_expiry"), type: "date" },
    { key: "papers_state", label: t("f.papers"), type: "badge", labels: states(t), tones: STATE_TONES },
    { key: "fine_payer", label: t("f.fine_payer"), type: "badge", labels: labels(t, "fine_payer", FINE_PAYERS) },
    { key: "bills", label: t("f.bills"), type: "number" },
    { key: "status", label: t("f.status"), type: "badge", labels: labels(t, "vehicle_status", VEHICLE_STATUSES), tones: STATUS_TONES },
  ],
});

const paperFields = ({ t, options }, editing) => [
  {
    name: "vehicle_id",
    label: t("f.vehicle"),
    type: "select",
    required: true,
    readOnly: editing,
    options: options.vehicles.map((v) => ({ value: v.id, label: `${v.reg_no} — ${v.name}` })),
  },
  { name: "paper_type", label: t("f.paper_type"), type: "select", required: true, readOnly: editing, options: opts(t, "paper", PAPERS) },
  { name: "reference_no", label: t("f.reference_no") },
  { name: "cost", label: t("f.cost"), type: "number", step: "0.01" },
  { name: "issue_date", label: t("f.issue_date"), type: "date" },
  { name: "expiry_date", label: t("f.expiry_date"), type: "date" },
  remarks(t),
];

const papers = fleetScreen({
  resource: "transport-papers",
  screen: "vehicle-papers",
  key: "paper",
  options: true,
  booleans: [],
  header: ({ t }) => ({
    searchLeft: true,
    searchPlaceholder: t("f.reg_no"),
    check: { key: "is_current", label: t("paper.current_only") },
    pick: { key: "state", label: t("f.state"), all: t("all"), options: ["EXPIRED", "DUE", "OK", "HISTORY"].map((s) => ({ value: s, label: t(`opt.state.${s}`) })) },
  }),
  fields: (extra) => paperFields(extra, false),
  editFields: (extra) => paperFields(extra, true),
  columns: ({ t }) => [
    { key: "reg_no", label: t("f.reg_no"), type: "mono" },
    { key: "paper_type", label: t("f.paper_type"), type: "badge", labels: labels(t, "paper", PAPERS) },
    { key: "reference_no", label: t("f.reference_no") },
    { key: "issue_date", label: t("f.issue_date"), type: "date" },
    { key: "expiry_date", label: t("f.expiry_date"), type: "date" },
    { key: "days_left", label: t("f.days_left"), type: "number" },
    { key: "state", label: t("f.state"), type: "badge", labels: states(t), tones: STATE_TONES },
    { key: "cost", label: t("f.cost"), type: "number", grouping: true },
  ],
});

const components = fleetScreen({
  resource: "transport-components",
  screen: "tyres-batteries",
  key: "component",
  options: true,
  booleans: [],
  header: ({ t }) => ({ pick: { key: "kind", label: t("f.kind"), all: t("all"), options: opts(t, "component", ["TYRE", "BATTERY"]) } }),
  fields: ({ t, options }) => [
    { name: "vehicle_id", label: t("f.vehicle"), type: "select", required: true, options: options.vehicles.map((v) => ({ value: v.id, label: `${v.reg_no} — ${v.name}` })) },
    { name: "kind", label: t("f.kind"), type: "select", required: true, options: opts(t, "component", ["TYRE", "BATTERY"]) },
    { name: "serial_no", label: t("f.serial_no") },
    { name: "brand", label: t("f.brand") },
    { name: "position", label: t("f.position") },
    { name: "cost", label: t("f.cost"), type: "number", step: "0.01" },
    { name: "fitted_on", label: t("f.fitted_on"), type: "date", required: true },
    { name: "fitted_km", label: t("f.fitted_km"), type: "number" },
    { name: "replace_after_km", label: t("f.replace_after_km"), type: "number" },
    { name: "replace_by", label: t("f.replace_by"), type: "date" },
    { name: "removed_on", label: t("f.removed_on"), type: "date" },
    { name: "removed_km", label: t("f.removed_km"), type: "number" },
    remarks(t),
  ],
  columns: ({ t }) => [
    { key: "reg_no", label: t("f.reg_no"), type: "mono" },
    { key: "kind", label: t("f.kind"), type: "badge", labels: labels(t, "component", ["TYRE", "BATTERY"]) },
    { key: "serial_no", label: t("f.serial_no") },
    { key: "brand", label: t("f.brand") },
    { key: "position", label: t("f.position") },
    { key: "fitted_on", label: t("f.fitted_on"), type: "date" },
    { key: "fitted_km", label: t("f.fitted_km"), type: "number", grouping: true },
    { key: "replace_by", label: t("f.replace_by"), type: "date" },
    { key: "state", label: t("f.state"), type: "badge", labels: states(t), tones: STATE_TONES },
  ],
});

const driverFields = ({ t, options }, editing) => [
  { name: "driver_type", label: t("f.driver_type"), type: "select", required: true, readOnly: editing, default: "COMPANY", options: opts(t, "driver_type", DRIVER_TYPES), help: editing ? undefined : t("driver.rental_hint") },
  {
    name: "employee_id",
    label: t("f.employee"),
    type: "select",
    required: true,
    showWhen: { field: "driver_type", value: "COMPANY" },
    options: options.employees.map((e) => ({ value: e.id, label: `${e.code} — ${e.name}${e.designation ? ` (${e.designation})` : ""}` })),
    help: t("driver.hr_hint"),
  },
  {
    name: "vendor_id",
    label: t("f.vendor"),
    type: "select",
    required: true,
    showWhen: { field: "driver_type", value: "RENTAL" },
    options: options.vendors.filter((v) => v.active).map((v) => ({ value: v.id, label: v.name })),
  },
  { name: "name", label: t("f.name") },
  { name: "phone", label: t("f.phone"), placeholder: "01XXXXXXXXX" },
  { name: "nid", label: t("f.nid") },
  { name: "licence_no", label: t("f.licence_no") },
  { name: "licence_class", label: t("f.licence_class"), type: "select", options: opts(t, "licence", LICENCES) },
  { name: "licence_expiry", label: t("f.licence_expiry"), type: "date" },
  { name: "holiday_pay", label: t("f.holiday_pay"), type: "checkbox", default: false, help: t("f.holiday_pay_hint") },
  // His own way and rate, else the Pay Setting's for his type (user, 2026-12-02).
  { name: "holiday_mode", label: t("f.own_holiday_mode"), type: "select", options: opts(t, "pay_mode", ["FIXED", "HOURLY", "KM"]), help: t("f.own_mode_hint") },
  { name: "holiday_rate", label: t("f.own_holiday_rate"), type: "number", step: "0.01", showWhen: { field: "holiday_mode", in: ["FIXED", "HOURLY", "KM"] }, help: t("f.own_rate_hint") },
  { name: "ot_mode", label: t("f.own_ot_mode"), type: "select", options: opts(t, "pay_mode", ["NONE", "FIXED", "HOURLY", "KM"]), help: t("f.own_mode_hint") },
  { name: "ot_rate", label: t("f.own_ot_rate"), type: "number", step: "0.01", showWhen: { field: "ot_mode", in: ["FIXED", "HOURLY", "KM"] }, help: t("f.own_rate_hint") },
  { name: "vehicle_ids", label: t("f.vehicles"), type: "multipick", placeholder: t("f.vehicles_pick"), options: options.vehicles.map((v) => ({ value: v.id, label: `${v.reg_no} — ${v.name}` })) },
  remarks(t),
  active(t),
];

const drivers = fleetScreen({
  resource: "transport-drivers",
  screen: "drivers",
  key: "driver",
  titleKey: "name",
  options: true,
  view: ({ t }) => [
    { key: "photo_url", label: t("dphoto.photo"), type: "image", big: true },
    { key: "licence_photo_url", label: t("dphoto.licence"), type: "image", big: true },
    { key: "driver_code", label: t("f.driver_code"), type: "mono" },
    { key: "name", label: t("f.name") },
    { key: "driver_type", label: t("f.driver_type"), type: "badge", labels: labels(t, "driver_type", DRIVER_TYPES) },
    { key: "vendor", label: t("f.vendor") },
    { key: "phone", label: t("f.phone") },
    { key: "nid", label: t("f.nid") },
    { key: "licence_no", label: t("f.licence_no") },
    { key: "licence_class", label: t("f.licence_class"), type: "badge", labels: labels(t, "licence", LICENCES) },
    { key: "licence_expiry", label: t("f.licence_expiry"), type: "date" },
    { key: "licence_state", label: t("f.state"), type: "badge", labels: states(t), tones: STATE_TONES },
    { key: "licence_days_left", label: t("f.days_left"), type: "number" },
    { key: "holiday_pay", label: t("f.holiday_pay"), type: "yesno" },
    { key: "holiday_mode", label: t("f.own_holiday_mode"), type: "badge", labels: labels(t, "pay_mode", ["FIXED", "HOURLY", "KM"]) },
    { key: "holiday_rate", label: t("f.own_holiday_rate"), type: "number" },
    { key: "ot_mode", label: t("f.own_ot_mode"), type: "badge", labels: labels(t, "pay_mode", ["NONE", "FIXED", "HOURLY", "KM"]) },
    { key: "ot_rate", label: t("f.own_ot_rate"), type: "number" },
    { key: "active", label: t("f.status"), type: "status" },
    { key: "vehicles", label: t("f.vehicles"), type: "list", span: 2 },
    { key: "remarks", label: t("f.remarks"), span: 2 },
  ],
  header: ({ t }) => ({ pick: { key: "driver_type", label: t("f.driver_type"), all: t("all"), options: opts(t, "driver_type", DRIVER_TYPES) } }),
  // The drivers' app (step 4): Transport gives a driver a PIN, or takes the app away.
  extraAction: ({ t, options }) => [
    <DriverPhotosButton key="driver-photos" drivers={options.drivers} />,
    <DialogFormButton
      key="driver-app-pin"
      label={t("app.pin_btn")}
      title={t("app.pin_title")}
      description={t("app.pin_hint")}
      fields={[
        { name: "driver_id", label: t("f.driver"), type: "select", required: true, options: options.drivers.map((d) => ({ value: d.id, label: `${d.name} — ${d.driver_code ?? ""}` })) },
        { name: "what", label: t("app.what"), type: "select", required: true, default: "GIVE", options: ["GIVE", "TAKE"].map((v) => ({ value: v, label: t(`app.what_opt.${v}`) })) },
        { name: "pin", label: t("app.pin"), required: true, placeholder: "6 digits", showWhen: { field: "what", value: "GIVE" }, help: t("app.pin_rule") },
      ]}
      action={actions.driverAppPin}
      submitLabel={t("save")}
    />,
  ],
  booleans: ["active", "holiday_pay"],
  fields: (extra) => driverFields(extra, false),
  editFields: (extra) => driverFields(extra, true),
  columns: ({ t }) => [
    { key: "photo_url", label: t("dphoto.col"), type: "image" },
    { key: "driver_code", label: t("f.driver_code"), type: "mono" },
    { key: "name", label: t("f.name") },
    { key: "driver_type", label: t("f.driver_type"), type: "badge", labels: labels(t, "driver_type", DRIVER_TYPES) },
    { key: "vendor", label: t("f.vendor") },
    { key: "phone", label: t("f.phone") },
    { key: "licence_no", label: t("f.licence_no") },
    { key: "licence_class", label: t("f.licence_class"), type: "badge", labels: labels(t, "licence", LICENCES) },
    { key: "licence_expiry", label: t("f.licence_expiry"), type: "date" },
    { key: "licence_state", label: t("f.state"), type: "badge", labels: states(t), tones: STATE_TONES },
    { key: "vehicles", label: t("f.vehicles"), type: "list" },
    { key: "app", label: t("app.col"), type: "yesno" },
    statusCol(t),
  ],
});

const vendors = fleetScreen({
  resource: "transport-vendors",
  screen: "rental-vendors",
  key: "vendor",
  plain: true,
  fields: ({ t }) => [
    { name: "code", label: t("f.code"), placeholder: "VEN-001", help: t("vendor.code_hint") },
    { name: "name", label: t("f.name"), required: true },
    { name: "contact_person", label: t("f.contact_person") },
    { name: "phone", label: t("f.phone"), placeholder: "01XXXXXXXXX" },
    { name: "email", label: t("f.email"), type: "email" },
    { name: "trade_license_no", label: t("f.trade_license_no") },
    { name: "address", label: t("f.address"), type: "textarea" },
    remarks(t),
    active(t),
  ],
  columns: ({ t }) => [
    { key: "code", label: t("f.code"), type: "mono" },
    { key: "name", label: t("f.name") },
    { key: "contact_person", label: t("f.contact_person") },
    { key: "phone", label: t("f.phone") },
    { key: "vehicles", label: t("screens.vehicles"), type: "number" },
    { key: "drivers", label: t("screens.drivers"), type: "number" },
    statusCol(t),
  ],
});

const contracts = fleetScreen({
  resource: "transport-contracts",
  screen: "rental-contracts",
  key: "contract",
  options: true,
  fields: ({ t, options }) => [
    { name: "vendor_id", label: t("f.vendor"), type: "select", required: true, options: options.vendors.filter((v) => v.active).map((v) => ({ value: v.id, label: v.name })) },
    {
      name: "vehicle_id",
      label: t("f.vehicle"),
      type: "select",
      options: options.vehicles.filter((v) => v.ownership === "RENTAL").map((v) => ({ value: v.id, label: `${v.reg_no} — ${v.name}` })),
    },
    { name: "billing_type", label: t("f.billing_type"), type: "select", required: true, default: "KM", options: opts(t, "billing", BILLING) },
    { name: "rate", label: t("f.rate"), type: "number", step: "0.01", required: true, help: t("contract.rate_hint"), showWhen: { field: "billing_type", in: ["KM", "DAY", "TRIP"] } },
    { name: "monthly_amount", label: t("f.monthly_amount"), type: "number", step: "0.01", required: true, showWhen: { field: "billing_type", value: "MONTHLY" } },
    { name: "km_limit", label: t("f.km_limit"), type: "number", showWhen: { field: "billing_type", value: "MONTHLY" } },
    { name: "extra_km_rate", label: t("f.extra_km_rate"), type: "number", step: "0.01", showWhen: { field: "billing_type", value: "MONTHLY" } },
    { name: "start_date", label: t("f.start_date"), type: "date", required: true },
    { name: "end_date", label: t("f.end_date"), type: "date" },
    remarks(t),
    active(t),
  ],
  columns: ({ t }) => [
    { key: "contract_no", label: t("f.contract_no"), type: "mono" },
    { key: "vendor", label: t("f.vendor") },
    { key: "reg_no", label: t("f.vehicle"), type: "mono" },
    { key: "billing_type", label: t("f.billing_type"), type: "badge", labels: labels(t, "billing", BILLING) },
    { key: "rate", label: t("f.rate"), type: "number", grouping: true },
    { key: "monthly_amount", label: t("f.monthly_amount"), type: "number", grouping: true },
    { key: "start_date", label: t("f.start_date"), type: "date" },
    { key: "end_date", label: t("f.end_date"), type: "date" },
    { key: "state", label: t("f.state"), type: "badge", labels: states(t), tones: STATE_TONES },
  ],
});

const destinations = fleetScreen({
  resource: "transport-destinations",
  screen: "destinations",
  key: "destination",
  manage: "transport.setup",
  plain: true,
  fields: ({ t }) => [
    { name: "code", label: t("f.code"), placeholder: "DST-001", help: t("destination.code_hint") },
    { name: "name", label: t("f.name"), required: true },
    { name: "distance_km", label: t("f.distance_km"), type: "number", step: "0.1" },
    { name: "address", label: t("f.address"), type: "textarea" },
    remarks(t),
    active(t),
  ],
  columns: ({ t }) => [
    { key: "code", label: t("f.code"), type: "mono" },
    { key: "name", label: t("f.name") },
    { key: "address", label: t("f.address") },
    { key: "distance_km", label: t("f.distance_km"), type: "number" },
    statusCol(t),
  ],
});

/** Fixed, by the hour or by the km (user, 2026-12-02); a driver may have his own. */
const PAY_MODES = ["FIXED", "HOURLY", "KM"];
const payLabel = (t, mode, amount, rate) => {
  const n = (v) => Number(v ?? 0).toLocaleString("en-US");
  if (mode === "NONE") return t("opt.pay_mode.NONE");
  if (mode === "HOURLY") return t("setting.per_hour", { rate: n(rate) });
  if (mode === "KM") return t("setting.per_km", { rate: n(rate) });
  return n(amount);
};

const settings = fleetScreen({
  resource: "transport-settings",
  decorate: (row, { t }) => ({
    ...row,
    holiday_label: payLabel(t, row.holiday_mode, row.holiday_duty_amount, row.holiday_rate),
    ot_label: payLabel(t, row.ot_mode, row.ot_amount, row.ot_rate),
  }),
  screen: "pay-settings",
  key: "setting",
  manage: "transport.setup",
  options: true,
  booleans: [],
  plain: true,
  fields: ({ t, options }) => [
    { name: "driver_type", label: t("f.driver_type"), type: "select", required: true, options: opts(t, "driver_type", DRIVER_TYPES) },
    { name: "factory_id", label: t("f.factory"), type: "select", options: options.factories.map((f) => ({ value: f.id, label: `${f.code} — ${f.name}` })), help: t("setting.factory_hint") },
    { name: "effective_from", label: t("f.effective_from"), type: "date", required: true },
    { name: "duty_limit_hours", label: t("f.duty_limit_hours"), type: "number", step: "0.5", default: "12", help: t("setting.limit_hint") },
    { name: "duty_start", label: t("f.duty_start"), type: "time", required: true, default: "08:00" },
    { name: "duty_end", label: t("f.duty_end"), type: "time", required: true, default: "17:00" },
    { name: "ot_mode", label: t("f.ot_mode"), type: "select", required: true, default: "HOURLY", options: opts(t, "pay_mode", PAY_MODES), help: t("setting.ot_hint") },
    { name: "ot_amount", label: t("f.ot_amount"), type: "number", step: "0.01", showWhen: { field: "ot_mode", value: "FIXED" } },
    { name: "ot_rate", label: t("f.ot_rate"), type: "number", step: "0.01", showWhen: { field: "ot_mode", in: ["HOURLY", "KM"] }, help: t("setting.rate_hint") },
    { name: "holiday_mode", label: t("f.holiday_mode"), type: "select", required: true, default: "FIXED", options: opts(t, "pay_mode", PAY_MODES), help: t("setting.holiday_hint") },
    { name: "holiday_duty_amount", label: t("f.holiday_duty_amount"), type: "number", step: "0.01", showWhen: { field: "holiday_mode", value: "FIXED" } },
    { name: "holiday_rate", label: t("f.holiday_rate"), type: "number", step: "0.01", showWhen: { field: "holiday_mode", in: ["HOURLY", "KM"] }, help: t("setting.rate_hint") },
    remarks(t),
  ],
  columns: ({ t }) => [
    { key: "driver_type", label: t("f.driver_type"), type: "badge", labels: labels(t, "driver_type", DRIVER_TYPES) },
    { key: "factory", label: t("f.factory") },
    { key: "effective_from", label: t("f.effective_from"), type: "date" },
    { key: "duty_start", label: t("f.duty_start"), type: "mono" },
    { key: "duty_end", label: t("f.duty_end"), type: "mono" },
    { key: "ot_label", label: t("f.ot_mode") },
    { key: "holiday_label", label: t("f.holiday_mode") },
    { key: "duty_limit_hours", label: t("f.duty_limit_hours"), type: "number" },
    { key: "state", label: t("f.state"), type: "badge", labels: states(t), tones: STATE_TONES },
  ],
});

async function maintenanceBills() {
  // Transport's own workbook layout (user, 2026-12-03): the vehicles down the left, the chosen one's statement by month.
  const [initial, lists, options] = await Promise.all([apiFetch("/transport/maintenance-bills/summary?by=reg_no"), apiFetch("/transport/maintenance-bills/filters"), apiFetch("/transport/options")]);
  return <MaintenanceBills initial={initial} lists={lists} workshops={options.workshops ?? []} />;
}

/** New Request (step 2): the pickup point, where to, when, who travels, the phone the driver calls and why — straight to the Transport admin. */
async function newRequest({ t }) {
  const options = await apiFetch("/transport/options");
  const places = options.destinations.map((d) => ({ value: d.id, label: d.name }));
  return (
    <EntryForm
      title={t("req.form_title")}
      description={t("req.form_hint")}
      action={actions.createRequest}
      successHref="/transport/my-requests"
      submitLabel={t("req.submit")}
      columns={2}
      fields={[
        { name: "from_place", label: t("req.f.from_place"), required: true, placeholder: "Mirpur 12", help: t("req.from_hint") },
        { name: "contact_phone", label: t("req.f.contact_phone"), placeholder: "01XXXXXXXXX" },
        { name: "to_destination_id", label: t("req.f.to"), type: "select", options: places, help: t("req.to_hint") },
        { name: "to_place", label: t("req.f.to_place") },
        { name: "trip_kind", label: t("req.f.trip_kind"), type: "select", required: true, default: "ONE_WAY", options: ["ONE_WAY", "ROUND"].map((k) => ({ value: k, label: t(`req.kind.${k}`) })) },
        { name: "depart_date", label: t("req.f.depart_date"), type: "date", required: true },
        { name: "depart_time", label: t("req.f.depart_time"), type: "time", required: true },
        { name: "extra_passengers", label: t("req.f.extra_passengers"), type: "number", help: t("req.extra_hint") },
        {
          name: "passenger_ids",
          label: t("req.f.passenger_names"),
          type: "multipick",
          placeholder: t("req.passengers_pick"),
          help: t("req.passengers_hint"),
          options: options.employees.map((e) => ({ value: e.id, label: `${e.code} — ${e.name}${e.designation ? ` (${e.designation})` : ""}` })),
        },
        { name: "purpose", label: t("req.f.purpose"), type: "textarea", required: true },
        { name: "remarks", label: t("f.remarks"), type: "textarea" },
      ]}
    />
  );
}

async function myRequests() {
  const rows = await apiFetch("/transport/requests?scope=mine");
  return <RequestsBoard initial={rows} />;
}

async function requests({ permissions }) {
  const [rows, options] = await Promise.all([apiFetch("/transport/requests?scope=all"), apiFetch("/transport/options")]);
  return <RequestsBoard admin canApprove={permissions.includes("transport.trip.approve")} initial={rows} options={{ vehicles: options.vehicles, drivers: options.drivers }} />;
}

async function trips({ permissions }) {
  const canManage = permissions.includes("transport.manage");
  const [rows, options] = await Promise.all([apiFetch("/transport/trips"), canManage ? apiFetch("/transport/options") : Promise.resolve({ vehicles: [], drivers: [] })]);
  return <TripsBoard initial={rows} options={{ vehicles: options.vehicles, drivers: options.drivers }} canManage={canManage} canApprove={permissions.includes("transport.trip.approve")} canEdit={permissions.includes("transport.edit")} />;
}

async function dailyDuty({ permissions }) {
  const [initial, options] = await Promise.all([apiFetch("/transport/duties"), apiFetch("/transport/options")]);
  const canRun = permissions.includes("transport.manage") || permissions.includes("transport.trip");
  return <DailyDuty initial={initial} drivers={options.drivers} canRun={canRun} canManage={permissions.includes("transport.edit")} />;
}

const vehicleOptions = (options) => options.vehicles.map((v) => ({ value: v.id, label: `${v.reg_no} — ${v.name}` }));
const driverOptions = (t, options) => options.drivers.map((d) => ({ value: d.id, label: `${d.name} (${t(`opt.driver_type.${d.driver_type}`)})` }));

/* Step 3 — costs. */
async function fuel({ permissions }) {
  const [rows, options] = await Promise.all([apiFetch("/erp/transport-fuel"), apiFetch("/transport/options")]);
  return <FuelBoard initial={rows} options={options} canManage={permissions.includes("transport.manage")} />;
}

async function driverAdvances({ permissions }) {
  const [rows, options] = await Promise.all([apiFetch("/transport/advances"), apiFetch("/transport/options")]);
  return <AdvancesBoard initial={rows} drivers={options.drivers} vehicles={options.vehicles} canManage={permissions.includes("transport.manage")} canApprove={permissions.includes("transport.approve")} />;
}

async function meterChanges({ permissions }) {
  const [rows, options] = await Promise.all([apiFetch("/transport/meter-changes"), apiFetch("/transport/options")]);
  return <MeterChanges initial={rows} vehicles={options.vehicles} canManage={permissions.includes("transport.manage")} canApprove={permissions.includes("transport.approve")} />;
}

/* Step 5 — reports. */
async function dashboard({ t }) {
  return <TransportDashboard data={await apiFetch("/transport/dashboard")} t={t} />;
}
async function costReport() {
  return <CostReport initial={await apiFetch("/transport/reports/costs")} />;
}
async function fuelReport() {
  return <FuelReport initial={await apiFetch("/transport/reports/fuel")} />;
}
async function driverReport() {
  return <DriverReport initial={await apiFetch("/transport/reports/drivers")} />;
}
async function departmentUsage() {
  return <DepartmentUsage initial={await apiFetch("/transport/reports/departments")} />;
}

async function workshops({ permissions }) {
  return <WorkshopsBoard rows={await apiFetch("/erp/transport-workshops")} canManage={permissions.includes("transport.setup")} />;
}

const servicePlans = fleetScreen({
  resource: "transport-service-plans",
  screen: "service-plans",
  key: "plan",
  options: true,
  header: ({ t }) => ({ pick: { key: "state", label: t("f.state"), all: t("all"), options: ["OVERDUE", "DUE", "OK"].map((s) => ({ value: s, label: t(`opt.state.${s}`) })) } }),
  fields: ({ t, options }) => [
    { name: "vehicle_id", label: t("f.vehicle"), type: "select", required: true, options: vehicleOptions(options) },
    { name: "name", label: t("plan.f.name"), required: true, placeholder: t("plan.f.name_hint") },
    { name: "every_km", label: t("plan.f.every_km"), type: "number" },
    { name: "every_days", label: t("plan.f.every_days"), type: "number" },
    { name: "last_km", label: t("plan.f.last_km"), type: "number" },
    { name: "last_on", label: t("plan.f.last_on"), type: "date" },
    remarks(t),
    active(t),
  ],
  columns: ({ t }) => [
    { key: "reg_no", label: t("f.reg_no"), type: "mono" },
    { key: "name", label: t("plan.f.name") },
    { key: "every_km", label: t("plan.f.every_km"), type: "number", grouping: true },
    { key: "every_days", label: t("plan.f.every_days"), type: "number" },
    { key: "last_on", label: t("plan.f.last_on"), type: "date" },
    { key: "next_km", label: t("plan.f.next_km"), type: "number", grouping: true },
    { key: "odometer_km", label: t("f.odometer_km"), type: "number", grouping: true },
    { key: "next_on", label: t("plan.f.next_on"), type: "date" },
    { key: "state", label: t("f.state"), type: "badge", labels: { ...states(t), OK: t("fuel.ok") }, tones: STATE_TONES },
  ],
});

const fines = fleetScreen({
  resource: "transport-fines",
  screen: "traffic-fines",
  key: "fine",
  options: true,
  booleans: [],
  header: ({ t }) => ({ pick: { key: "status", label: t("f.status"), all: t("all"), options: ["UNPAID", "PAID"].map((s) => ({ value: s, label: t(`fine.status.${s}`) })) } }),
  fields: ({ t, options }) => [
    { name: "case_no", label: t("fine.f.case_no"), required: true },
    { name: "case_date", label: t("fine.f.case_date"), type: "date", required: true },
    { name: "vehicle_id", label: t("f.vehicle"), type: "select", required: true, options: vehicleOptions(options) },
    { name: "driver_id", label: t("f.driver"), type: "select", options: driverOptions(t, options), help: t("fine.driver_hint") },
    { name: "reason", label: t("fine.f.reason"), required: true },
    { name: "amount", label: t("f.amount"), type: "number", step: "0.01", required: true },
    { name: "payer", label: t("f.fine_payer"), type: "select", options: opts(t, "fine_payer", FINE_PAYERS), help: t("fine.payer_hint") },
    { name: "documents_held", label: t("fine.f.documents_held") },
    { name: "status", label: t("f.status"), type: "select", default: "UNPAID", options: ["UNPAID", "PAID"].map((s) => ({ value: s, label: t(`fine.status.${s}`) })) },
    { name: "paid_on", label: t("fine.f.paid_on"), type: "date" },
    remarks(t),
  ],
  columns: ({ t }) => [
    { key: "case_no", label: t("fine.f.case_no"), type: "mono" },
    { key: "case_date", label: t("fine.f.case_date"), type: "date" },
    { key: "reg_no", label: t("f.reg_no"), type: "mono" },
    { key: "driver", label: t("f.driver") },
    { key: "reason", label: t("fine.f.reason") },
    { key: "amount", label: t("f.amount"), type: "number", grouping: true },
    { key: "payer", label: t("f.fine_payer"), type: "badge", labels: labels(t, "fine_payer", FINE_PAYERS) },
    { key: "documents_held", label: t("fine.f.documents_held") },
    { key: "status", label: t("f.status"), type: "badge", labels: { UNPAID: t("fine.status.UNPAID"), PAID: t("fine.status.PAID") }, tones: { UNPAID: "warning", PAID: "success" } },
    { key: "rental_bill", label: t("fine.f.rental_bill"), type: "mono" },
  ],
});

async function maintenance({ permissions }) {
  const [rows, options, plans] = await Promise.all([apiFetch("/transport/maintenance"), apiFetch("/transport/options"), apiFetch("/erp/transport-service-plans")]);
  return <MaintenanceJobs initial={rows} vehicles={options.vehicles.filter((v) => v.status !== "DISPOSED")} plans={plans} workshops={options.workshops} canEdit={permissions.includes("transport.edit")} />;
}

async function rentalBills({ permissions }) {
  return (
    <RentalBills initial={await apiFetch("/transport/rental-bills")} canManage={permissions.includes("transport.manage")} canApprove={permissions.includes("transport.approve")} />
  );
}

async function driverPay({ permissions }) {
  return <DriverPay initial={await apiFetch("/transport/driver-pay")} canManage={permissions.includes("transport.manage")} canApprove={permissions.includes("transport.approve")} />;
}

async function vehicleSchedule() {
  return <VehicleSchedule initial={await apiFetch("/transport/schedule")} />;
}

export const SCREENS = {
  "new-request": newRequest,
  "my-requests": myRequests,
  requests,
  trips,
  "vehicle-schedule": vehicleSchedule,
  "daily-duty": dailyDuty,
  fuel,
  maintenance,
  "service-plans": servicePlans,
  "traffic-fines": fines,
  "rental-bills": rentalBills,
  "driver-pay": driverPay,
  "driver-advances": driverAdvances,
  "meter-changes": meterChanges,
  dashboard,
  "cost-report": costReport,
  "fuel-report": fuelReport,
  "driver-report": driverReport,
  "department-usage": departmentUsage,
  workshops,
  vehicles,
  "vehicle-papers": papers,
  "tyres-batteries": components,
  drivers,
  "rental-vendors": vendors,
  "rental-contracts": contracts,
  "maintenance-bills": maintenanceBills,
  destinations,
  "pay-settings": settings,
};
