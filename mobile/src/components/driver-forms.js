/**
 * The driver's forms (Transport step 4, part 2; plan §11.2), each a popup
 * over Today: begin or end the rental vehicle's day, start or end a trip
 * (an office vehicle with the km and the odometer's photo, a rental one only
 * the time), a road expense with its receipt, a fuel fill, a breakdown. What
 * is pressed is kept on the phone and sent (lib/driver-queue), so a phone
 * with no network loses nothing.
 */
import { useEffect, useState } from "react";
import { Image, Pressable, View } from "react-native";
import { Camera, Check, ImagePlus, X } from "lucide-react-native";
import { Alert, Button, Chip, Input, Popup, Text } from "./ui";
import { PhotoCapture } from "./machinery";
import { t } from "../lib/i18n";
import { dhakaNow, keepAction } from "../lib/driver-queue";
import { fonts, space } from "../theme/tokens";
import { useColors } from "../theme/theme";

const m = (key, params) => t("mobile", `drv.${key}`, params);
const EXPENSE_KINDS = ["TOLL", "PARKING", "FERRY", "FUEL", "OTHER"];

/** A photo from the camera: taken, seen small, taken again. */
function PhotoField({ label, value, onChange, required = false }) {
  const colors = useColors();
  const [open, setOpen] = useState(false);

  return (
    <View style={{ gap: space[2] }}>
      <Text variant="label">
        {label}
        {required ? " *" : ""}
      </Text>
      <Pressable accessibilityRole="button" onPress={() => setOpen(true)} style={{ flexDirection: "row", alignItems: "center", gap: space[3], padding: space[2], borderRadius: 12, borderWidth: 1, borderStyle: "dashed", borderColor: colors.border }}>
        {value ? (
          <Image source={{ uri: value }} style={{ width: 64, height: 64, borderRadius: 8 }} />
        ) : (
          <View style={{ width: 64, height: 64, borderRadius: 8, alignItems: "center", justifyContent: "center", backgroundColor: colors.surfaceMuted }}>
            <Camera size={26} color={colors.foregroundMuted} />
          </View>
        )}
        <Text tone={value ? "success" : "foregroundMuted"} style={{ flex: 1 }}>
          {value ? m("photo_taken") : m("photo_take")}
        </Text>
        {value ? <ImagePlus size={20} color={colors.brand} /> : null}
      </Pressable>
      <PhotoCapture
        open={open}
        onClose={() => setOpen(false)}
        onPhoto={(shot) => {
          setOpen(false);
          onChange(shot.uri);
        }}
      />
    </View>
  );
}

const digits = (v) => v.replace(/[^\d]/g, "");
const decimal = (v) => v.replace(/[^\d.]/g, "");

/** The popup's two buttons: cancel and the action. */
function Footer({ onClose, onDone, ready, label }) {
  return (
    <View style={{ flex: 1, width: "100%", flexDirection: "row", gap: space[3] }}>
      <Button variant="outline" icon={X} onPress={onClose} style={{ flex: 1 }}>
        {m("cancel")}
      </Button>
      <Button icon={Check} onPress={onDone} disabled={!ready} style={{ flex: 1 }}>
        {label}
      </Button>
    </View>
  );
}

/**
 * Begin or end a rental vehicle's day, or start or end a trip: the km and the
 * odometer's photo where they are needed (`withKm`).
 * @param {{ open: boolean, onClose: Function, onDone: Function, title: string, path: string, body?: object, withKm: boolean, lastKm?: number|null, label: string, hint?: string }} props
 */
export function StepForm({ open, onClose, onDone, title, path, body = {}, withKm, lastKm, label, hint }) {
  const [km, setKm] = useState("");
  const [photo, setPhoto] = useState(null);
  const below = withKm && km !== "" && lastKm !== null && lastKm !== undefined && Number(km) < Number(lastKm);

  useEffect(() => {
    if (open) {
      setKm("");
      setPhoto(null);
    }
  }, [open]);

  const done = () => {
    keepAction(path, { ...body, at: dhakaNow(), ...(withKm ? { km: Number(km) } : {}) }, withKm ? { photo_id: photo } : {}, title);
    onDone();
  };

  return (
    <Popup open={open} onClose={onClose} title={title} hint={hint} footer={<Footer onClose={onClose} onDone={done} ready={!withKm || (km !== "" && photo && !below)} label={label} />}>
      {withKm ? (
        <View style={{ gap: space[4] }}>
          <Input label={m("km")} value={km} onChangeText={(v) => setKm(digits(v))} keyboardType="number-pad" hint={lastKm !== null && lastKm !== undefined ? m("last_km", { km: Number(lastKm).toLocaleString("en-US") }) : undefined} error={below ? m("km_below") : undefined} />
          <PhotoField label={m("odometer_photo")} value={photo} onChange={setPhoto} required />
        </View>
      ) : (
        <Text tone="foregroundMuted">{m("time_only")}</Text>
      )}
    </Popup>
  );
}

/** A road expense on a running or ended trip: what, how much, a note and the receipt. */
export function ExpenseForm({ open, onClose, onDone, trip }) {
  const [kind, setKind] = useState("TOLL");
  const [amount, setAmount] = useState("");
  const [note, setNote] = useState("");
  const [photo, setPhoto] = useState(null);

  useEffect(() => {
    if (open) {
      setKind("TOLL");
      setAmount("");
      setNote("");
      setPhoto(null);
    }
  }, [open]);

  const done = () => {
    keepAction(`/transport/mobile/trips/${encodeURIComponent(trip)}/expenses`, { kind, amount: Number(amount), note: note || null }, { receipt_photo_id: photo }, `${m("expense")} · ${trip}`);
    onDone();
  };

  return (
    <Popup open={open} onClose={onClose} title={m("expense_title", { trip })} footer={<Footer onClose={onClose} onDone={done} ready={Number(amount) > 0} label={m("save")} />}>
      <View style={{ gap: space[4] }}>
        <View style={{ flexDirection: "row", flexWrap: "wrap", gap: space[2] }}>
          {EXPENSE_KINDS.map((k) => (
            <Chip key={k} on={kind === k} onPress={() => setKind(k)}>
              {m(`cost.${k}`)}
            </Chip>
          ))}
        </View>
        <Input label={m("amount")} value={amount} onChangeText={(v) => setAmount(decimal(v))} keyboardType="decimal-pad" />
        <Input label={m("note")} value={note} onChangeText={setNote} maxLength={255} />
        <PhotoField label={m("receipt")} value={photo} onChange={setPhoto} />
      </View>
    </Popup>
  );
}

/** A fuel fill for his vehicle: the km, litres, price (the last paid for this fuel), the pump and the receipt. */
export function FuelForm({ open, onClose, onDone, vehicle }) {
  const [km, setKm] = useState("");
  const [litres, setLitres] = useState("");
  const [price, setPrice] = useState("");
  const [station, setStation] = useState("");
  const [photo, setPhoto] = useState(null);
  const unit = vehicle?.fuel_type === "CNG" ? "m3" : vehicle?.fuel_type === "ELECTRIC" ? "kwh" : "litre";

  useEffect(() => {
    if (open) {
      setKm("");
      setLitres("");
      setPrice(vehicle?.fuel_price ? String(Number(vehicle.fuel_price)) : "");
      setStation("");
      setPhoto(null);
    }
  }, [open, vehicle]);

  const amount = Number(litres) * Number(price);
  const done = () => {
    keepAction(
      "/transport/mobile/fuel",
      { vehicle_id: vehicle.id, odometer_km: Number(km), litres: Number(litres), unit_price: Number(price), station: station || null, filled_at: dhakaNow() },
      { receipt_photo_id: photo },
      `${m("fuel")} · ${vehicle.reg_no}`,
    );
    onDone();
  };

  return (
    <Popup open={open} onClose={onClose} title={m("fuel_title", { reg: vehicle?.reg_no ?? "" })} footer={<Footer onClose={onClose} onDone={done} ready={km !== "" && Number(litres) > 0 && price !== ""} label={m("save")} />}>
      <View style={{ gap: space[4] }}>
        <Input label={m("km")} value={km} onChangeText={(v) => setKm(digits(v))} keyboardType="number-pad" hint={vehicle?.odometer_km ? m("last_km", { km: Number(vehicle.odometer_km).toLocaleString("en-US") }) : undefined} />
        <View style={{ flexDirection: "row", gap: space[3] }}>
          <View style={{ flex: 1 }}>
            <Input label={m(`qty.${unit}`)} value={litres} onChangeText={(v) => setLitres(decimal(v))} keyboardType="decimal-pad" />
          </View>
          <View style={{ flex: 1 }}>
            <Input label={m(`price.${unit}`)} value={price} onChangeText={(v) => setPrice(decimal(v))} keyboardType="decimal-pad" />
          </View>
        </View>
        {amount > 0 ? <Text style={{ fontFamily: fonts.semibold }}>{m("fuel_amount", { amount: amount.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 }) })}</Text> : null}
        <Input label={m("station")} value={station} onChangeText={setStation} maxLength={255} />
        <PhotoField label={m("receipt")} value={photo} onChange={setPhoto} />
      </View>
    </Popup>
  );
}

/** A breakdown: what is wrong and a photo; the vehicle leaves service and Transport hears at once. */
export function BreakdownForm({ open, onClose, onDone, vehicle }) {
  const [problem, setProblem] = useState("");
  const [km, setKm] = useState("");
  const [photo, setPhoto] = useState(null);

  useEffect(() => {
    if (open) {
      setProblem("");
      setKm("");
      setPhoto(null);
    }
  }, [open]);

  const done = () => {
    keepAction("/transport/mobile/breakdown", { vehicle_id: vehicle.id, kind: "BREAKDOWN", problem, odometer_km: km === "" ? null : Number(km), opened_at: dhakaNow() }, { photo_id: photo }, `${m("breakdown")} · ${vehicle.reg_no}`);
    onDone();
  };

  return (
    <Popup open={open} onClose={onClose} title={m("breakdown_title", { reg: vehicle?.reg_no ?? "" })} tone="danger" footer={<Footer onClose={onClose} onDone={done} ready={problem.trim().length > 2} label={m("report")} />}>
      <View style={{ gap: space[4] }}>
        <Alert tone="warning">{m("breakdown_hint")}</Alert>
        <Input label={m("problem")} value={problem} onChangeText={setProblem} multiline maxLength={2000} style={{ minHeight: 90 }} />
        <Input label={m("km")} value={km} onChangeText={(v) => setKm(digits(v))} keyboardType="number-pad" />
        <PhotoField label={m("trouble_photo")} value={photo} onChange={setPhoto} />
      </View>
    </Popup>
  );
}
