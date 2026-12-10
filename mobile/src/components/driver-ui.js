/**
 * The drivers' app's shared pieces (Transport step 4): the data a screen
 * shows at once from the phone and asks again in the background (polling
 * only while the screen is in front), a photo only the driver may fetch, the
 * trip card, the rental day's state, what waits on the phone, and the forms
 * popup a screen opens. Kept light so the app stays quick on a cheap phone.
 */
import { memo, useCallback, useEffect, useRef, useState } from "react";
import { Image, Linking, Pressable, View } from "react-native";
import { useFocusEffect } from "expo-router";
import Storage from "expo-sqlite/kv-store";
import { CheckCircle2, CloudOff, Flag, MapPin, Phone, Play, Plus, RefreshCw, Trash2, UserRound, Users } from "lucide-react-native";
import { clock12 } from "../../../frontend/src/lib/clock";
import { Button, Text } from "./ui";
import { SectionCard, StatusPill } from "./hero";
import { BreakdownForm, ExpenseForm, FuelForm, StepForm } from "./driver-forms";
import { dropAction, keepAction, retryAction, sendActions, waiting } from "../lib/driver-queue";
import { apiUrl, currentServer } from "../lib/server";
import { t } from "../lib/i18n";
import { useSession } from "../lib/session";
import { fonts, space } from "../theme/tokens";
import { useColors } from "../theme/theme";

export const m = (key, params) => t("mobile", `drv.${key}`, params);
export const hm = (at) => (at && at.length >= 16 ? clock12(at.slice(11, 16)) : "");
export const km = (n) => (n === null || n === undefined ? "—" : Number(n).toLocaleString("en-US"));
export const money = (n) => Number(n ?? 0).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const TONES = { SCHEDULED: "info", STARTED: "warning", COMPLETED: "success" };
export const tripPath = (no, step) => `/transport/mobile/trips/${encodeURIComponent(no)}/${step}`;

const readKept = (key) => {
  try {
    return JSON.parse(Storage.getItemSync(key) ?? "null");
  } catch {
    return null;
  }
};

/**
 * `path`'s answer, shown at once from the phone (what was seen last), then
 * asked again — on coming to the screen and every `every` ms while it is in
 * front, never in the background. What waits on the phone goes out first.
 */
export function useDriverData(path, key, every = 60000) {
  const { call } = useSession();
  const [data, setData] = useState(() => readKept(key));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const running = useRef(false);

  const load = useCallback(async () => {
    if (running.current) return;
    running.current = true;
    setBusy(true);
    try {
      await sendActions(call).catch(() => 0);
      const answer = await call(path);
      const kept = { ...answer, fetched_at: new Date().toISOString() };
      Storage.setItemSync(key, JSON.stringify(kept));
      setData(kept);
      setError(null);
    } catch (caught) {
      setError(caught.status === 0 ? null : caught.message);
    } finally {
      running.current = false;
      setBusy(false);
    }
  }, [call, path, key]);

  useFocusEffect(
    useCallback(() => {
      load();
      const timer = setInterval(load, every);
      return () => clearInterval(timer);
    }, [load, every]),
  );

  return { data, busy, error, load };
}

/** A photo only the signed-in driver may fetch (his own and his licence's), kept by the phone. */
export function DriverPhoto({ id, size = 56, round = true, style }) {
  const colors = useColors();
  const { bearer } = useSession();
  const server = currentServer();
  if (!id || !server) {
    return (
      <View style={[{ width: size, height: size, borderRadius: round ? size / 2 : 12, alignItems: "center", justifyContent: "center", backgroundColor: colors.brandSubtle ?? colors.surfaceMuted }, style]}>
        <UserRound size={size * 0.5} color={colors.brand} />
      </View>
    );
  }

  return (
    <Image
      source={{ uri: `${apiUrl(server)}/transport/mobile/files/${id}`, headers: { Authorization: `Bearer ${bearer()}` }, cache: "force-cache" }}
      style={[{ width: size, height: size, borderRadius: round ? size / 2 : 12, backgroundColor: colors.surfaceMuted }, style]}
      resizeMode="cover"
    />
  );
}

/** The last answer's time when there is no network. */
export function Stale({ data, online }) {
  const colors = useColors();
  if (!data?.fetched_at || online) return null;

  return (
    <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
      <CloudOff size={16} color={colors.warning} />
      <Text variant="small" tone="warning">
        {m("offline", { time: clock12(new Date(Date.parse(data.fetched_at) + 6 * 3600000).toISOString().slice(11, 16)) })}
      </Text>
    </View>
  );
}

/** What waits on the phone to be sent, and what the server refused (try again, or delete). */
export function Waiting({ list }) {
  const colors = useColors();
  if (!list.length) return null;

  return (
    <SectionCard icon={CloudOff} title={m("waiting_title", { n: list.length })}>
      {list.map((item) => (
        <View key={item.key} style={{ gap: 2, paddingTop: space[2], borderTopWidth: 1, borderTopColor: colors.border }}>
          <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
            <Text style={{ flex: 1, fontFamily: fonts.semibold }} numberOfLines={1}>
              {item.label}
            </Text>
            <Text variant="small" tone="foregroundMuted">
              {hm(item.at)}
            </Text>
          </View>
          {item.error ? (
            <View style={{ gap: space[2] }}>
              <Text variant="small" tone="danger">
                {item.error}
              </Text>
              <View style={{ flexDirection: "row", gap: space[2] }}>
                <Button variant="outline" icon={RefreshCw} onPress={() => retryAction(item.key)} style={{ flex: 1, minHeight: 40 }}>
                  {m("retry")}
                </Button>
                <Button variant="outline" icon={Trash2} onPress={() => dropAction(item.key)} style={{ flex: 1, minHeight: 40 }}>
                  {m("delete")}
                </Button>
              </View>
            </View>
          ) : (
            <Text variant="small" tone="warning">
              {m("waiting_send")}
            </Text>
          )}
        </View>
      ))}
    </SectionCard>
  );
}

/** A rental vehicle's day: not begun, running since when and from what km, or closed — or waiting on the phone. */
export function DayState({ duty, starting, ending }) {
  if (starting) return <StatusPill tone="warning" size="sm" label={m("day_starting")} />;
  if (ending) return <StatusPill tone="warning" size="sm" label={m("day_ending")} />;
  if (!duty) return <StatusPill tone="danger" size="sm" label={m("day_not_started")} />;
  if (duty.status === "OPEN") return <StatusPill tone="warning" size="sm" label={m("day_running", { time: hm(duty.started_at), km: km(duty.start_km) })} />;

  return <StatusPill tone="success" size="sm" label={m("day_closed", { km: km((duty.end_km ?? 0) - duty.start_km) })} />;
}

/** One trip: when, its number and state, where to, the vehicle, each pickup with the phone to call, its steps and expenses. */
export const TripCard = memo(function TripCard({ trip, actions, onStep, showDate = false }) {
  const colors = useColors();
  const { call } = useSession();
  const accepting = waiting(actions, tripPath(trip.trip_no, "accept"));
  const accepted = Boolean(trip.accepted_at) || accepting;
  const starting = waiting(actions, tripPath(trip.trip_no, "start"));
  const ending = waiting(actions, tripPath(trip.trip_no, "complete"));
  const status = ending ? "COMPLETED" : starting && trip.status === "SCHEDULED" ? "STARTED" : trip.status;
  const spent = (trip.expenses ?? []).reduce((n, e) => n + Number(e.amount), 0);
  const at = trip.started_at ?? trip.planned_start;

  return (
    <SectionCard style={status === "STARTED" ? { borderWidth: 2, borderColor: colors.warning } : null}>
      <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
        <Text style={{ fontFamily: fonts.bold, fontSize: 20 }}>{hm(at)}</Text>
        <Text tone="foregroundMuted" style={{ flex: 1 }} numberOfLines={1}>
          {showDate && at ? `${at.slice(8, 10)}/${at.slice(5, 7)} · ` : ""}
          {trip.trip_no}
        </Text>
        <StatusPill tone={TONES[status] ?? "brand"} size="sm" label={starting || ending ? m("waiting_send") : m(`status.${status}`)} />
      </View>
      <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
        <MapPin size={16} color={colors.brand} />
        <Text style={{ flex: 1, fontFamily: fonts.semibold }} numberOfLines={2}>
          {trip.destination ?? "—"}
        </Text>
      </View>
      <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
        <Users size={16} color={colors.foregroundMuted} />
        <Text tone="foregroundMuted">
          {m("people", { n: trip.passengers })} · {trip.reg_no}
          {trip.start_km !== null && trip.start_km !== undefined ? ` · ${km(trip.start_km)}${trip.end_km ? `–${km(trip.end_km)}` : ""} km` : ""}
        </Text>
      </View>
      {trip.pickups.map((p) => (
        <View key={p.request_no} style={{ gap: 2, paddingTop: space[2], borderTopWidth: 1, borderTopColor: colors.border }}>
          <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
            <Text style={{ fontFamily: fonts.semibold }}>{hm(p.at)}</Text>
            <Text style={{ flex: 1 }} numberOfLines={2}>
              {p.names.join(", ") || "—"}
            </Text>
          </View>
          <Text tone="foregroundMuted" numberOfLines={2}>
            {p.pickup} → {p.to}
          </Text>
          {p.phone ? (
            <Pressable accessibilityRole="button" accessibilityLabel={m("call", { phone: p.phone })} onPress={() => Linking.openURL(`tel:${p.phone}`)} hitSlop={6} style={{ flexDirection: "row", alignItems: "center", gap: space[2], alignSelf: "flex-start", minHeight: 40 }}>
              <Phone size={18} color={colors.brand} />
              <Text style={{ color: colors.brand, fontFamily: fonts.semibold }}>{p.phone}</Text>
            </Pressable>
          ) : null}
        </View>
      ))}
      {trip.expenses?.length ? (
        <Text variant="small" tone="foregroundMuted">
          {m("expenses_line", { n: trip.expenses.length, amount: money(spent) })}
        </Text>
      ) : null}
      {status === "SCHEDULED" && accepted ? (
        <View style={{ flexDirection: "row", alignItems: "center", gap: space[1.5] }}>
          <CheckCircle2 size={16} color={colors.success} />
          <Text variant="small" style={{ color: colors.success, fontFamily: fonts.semibold }}>
            {m("accepted")}
          </Text>
        </View>
      ) : null}
      {onStep && status === "SCHEDULED" && !accepted && !starting ? (
        <Text variant="small" tone="foregroundMuted">
          {m("accept_hint")}
        </Text>
      ) : null}
      {onStep ? (
        <View style={{ flexDirection: "row", gap: space[2], marginTop: space[1] }}>
          {/* Accept first (user, 2026-12-03) — the people hear he is coming; starting also accepts. */}
          {status === "SCHEDULED" && !accepted && !starting ? (
            <Button
              icon={CheckCircle2}
              onPress={() => {
                keepAction(tripPath(trip.trip_no, "accept"), {}, {}, `${m("accept")} · ${trip.trip_no}`);
                sendActions(call).catch(() => 0);
              }}
              style={{ flex: 1 }}
            >
              {m("accept")}
            </Button>
          ) : null}
          {status === "SCHEDULED" && !starting ? (
            <Button variant={accepted ? "primary" : "outline"} icon={Play} onPress={() => onStep("start", trip)} style={{ flex: 1 }}>
              {m("start")}
            </Button>
          ) : null}
          {status === "STARTED" && !ending ? (
            <Button icon={Flag} onPress={() => onStep("complete", trip)} disabled={starting} style={{ flex: 1 }}>
              {m("end")}
            </Button>
          ) : null}
          {(trip.status === "STARTED" || trip.status === "COMPLETED") && !starting ? (
            <Button variant="outline" icon={Plus} onPress={() => onStep("expense", trip)} style={{ flex: 1 }}>
              {m("expense")}
            </Button>
          ) : null}
        </View>
      ) : null}
    </SectionCard>
  );
});

/**
 * The forms a screen opens, one at a time: `form` = { type, trip? }, the
 * vehicle and day as Today knows them. `onDone` is called when one is kept.
 */
export function DriverForms({ form, setForm, vehicle, duty, forVehicle, onDone }) {
  const close = () => setForm(null);
  const done = () => {
    setForm(null);
    onDone?.();
  };
  const trip = form?.trip;

  return (
    <>
      <StepForm open={form?.type === "day-start"} onClose={close} onDone={done} title={m("day_start")} label={m("day_start")} path="/transport/mobile/duties" body={{ vehicle_id: vehicle?.id }} withKm lastKm={vehicle?.odometer_km} />
      <StepForm open={form?.type === "day-end"} onClose={close} onDone={done} title={m("day_end")} label={m("day_end")} path={duty ? `/transport/mobile/duties/${duty.id}/end` : ""} withKm lastKm={duty?.start_km} />
      <StepForm
        open={form?.type === "start"}
        onClose={close}
        onDone={done}
        title={m("trip_start", { trip: trip?.trip_no ?? "" })}
        label={m("start")}
        path={trip ? tripPath(trip.trip_no, "start") : ""}
        withKm={!trip?.by_day}
        lastKm={trip && vehicle && trip.vehicle_id === vehicle.id ? vehicle.odometer_km : null}
      />
      <StepForm open={form?.type === "complete"} onClose={close} onDone={done} title={m("trip_end", { trip: trip?.trip_no ?? "" })} label={m("end")} path={trip ? tripPath(trip.trip_no, "complete") : ""} withKm={!trip?.by_day} lastKm={trip?.start_km} />
      <ExpenseForm open={form?.type === "expense"} onClose={close} onDone={done} trip={trip?.trip_no ?? ""} />
      <FuelForm open={form?.type === "fuel"} onClose={close} onDone={done} vehicle={forVehicle} />
      <BreakdownForm open={form?.type === "breakdown"} onClose={close} onDone={done} vehicle={forVehicle} />
    </>
  );
}

export function useWatchQueue(actions, load) {
  // Something kept with no network: when it goes, the screen asks again.
  const before = useRef(actions.length);
  useEffect(() => {
    if (actions.length < before.current) load();
    before.current = actions.length;
  }, [actions.length, load]);
}
