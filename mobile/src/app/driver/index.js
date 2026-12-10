/**
 * A driver's Dashboard (Transport step 4; user, 2026-12-02): his photo and
 * name, his vehicle and — for a rental vehicle — its day, begun and ended
 * here; the trip under way (or the next one) with its steps; today's count;
 * this month's pay so far; his licence when it runs out soon; fuel and
 * breakdown for his vehicle; and what waits on the phone. One call, shown at
 * once from the phone and asked again while the screen is in front.
 */
import { useState } from "react";
import { Pressable, View } from "react-native";
import { router } from "expo-router";
import { Banknote, CalendarClock, Car, Fuel, IdCard, Play, RefreshCw, Siren, Square } from "lucide-react-native";
import { Alert, Button, Screen, Text } from "../../components/ui";
import { PageHero, SectionCard, StatusPill } from "../../components/hero";
import { DayState, DriverForms, DriverPhoto, Stale, TripCard, Waiting, km, m, money, useDriverData, useWatchQueue } from "../../components/driver-ui";
import { useActions, waiting } from "../../lib/driver-queue";
import { useSession } from "../../lib/session";
import { fonts, space } from "../../theme/tokens";

export default function DriverDashboard() {
  const { session, online } = useSession();
  const actions = useActions();
  const { data, busy, error, load } = useDriverData("/transport/mobile/today", "driver.today");
  const [form, setForm] = useState(null);
  useWatchQueue(actions, load);
  const profile = session?.profile;
  const driver = profile?.driver;

  if (session?.kind !== "DRIVER") return null;

  const vehicle = data?.vehicle;
  const duty = data?.duty;
  const counts = data?.counts ?? { total: 0, done: 0, left: 0, running: 0 };
  const trips = data?.trips ?? [];
  // The one under way, else the next one waiting.
  const focus = trips.find((tr) => tr.status === "STARTED") ?? trips.find((tr) => tr.status === "SCHEDULED");
  const forVehicle = vehicle ?? (focus ? { id: focus.vehicle_id, reg_no: focus.reg_no } : null);
  const dayStarting = vehicle && waiting(actions, "/transport/mobile/duties");
  const dayEnding = duty && waiting(actions, `/transport/mobile/duties/${duty.id}/end`);
  const licenceSoon = driver?.licence_days_left !== null && driver?.licence_days_left !== undefined && driver.licence_days_left <= 30;

  return (
    <Screen
      bleed
      tab
      header={
        <PageHero
          title={m("tab.dashboard")}
          right={
            <Pressable accessibilityRole="button" accessibilityLabel={m("refresh")} onPress={load} hitSlop={10} style={{ width: 40, height: 40, alignItems: "center", justifyContent: "center", borderRadius: 20, backgroundColor: "rgba(255,255,255,0.2)" }}>
              <RefreshCw size={20} color="#ffffff" />
            </Pressable>
          }
        />
      }
    >
      <View style={{ gap: space[4] }}>
        {profile?.pin_default ? (
          <Pressable accessibilityRole="button" onPress={() => router.push("/change-pin")}>
            <Alert tone="warning">{m("change_pin_first")}</Alert>
          </Pressable>
        ) : null}
        <Stale data={data} online={online} />
        {error ? <Alert>{error}</Alert> : null}
        <Waiting list={actions} />

        {/* Who he is: photo, name, ID, type. */}
        <Pressable accessibilityRole="button" onPress={() => router.navigate("/driver/account")}>
          <SectionCard>
            <View style={{ flexDirection: "row", alignItems: "center", gap: space[3] }}>
              <DriverPhoto id={driver?.photo_id} size={60} />
              <View style={{ flex: 1, minWidth: 0 }}>
                <Text style={{ fontFamily: fonts.bold, fontSize: 19 }} numberOfLines={1}>
                  {m("hello", { name: driver?.name ?? "" })}
                </Text>
                <Text tone="foregroundMuted" numberOfLines={1}>
                  {driver?.code} · {driver?.type === "RENTAL" ? m("rental") : m("company")}
                  {driver?.vendor ? ` · ${driver.vendor}` : ""}
                </Text>
              </View>
            </View>
          </SectionCard>
        </Pressable>

        {licenceSoon ? (
          <Pressable accessibilityRole="button" onPress={() => router.navigate("/driver/account")}>
            <Alert tone={driver.licence_days_left < 0 ? "danger" : "warning"}>{driver.licence_days_left < 0 ? m("licence_over", { n: -driver.licence_days_left }) : m("licence_soon", { n: driver.licence_days_left })}</Alert>
          </Pressable>
        ) : null}

        {/* His vehicle; a rental vehicle's day; fuel and breakdown. */}
        <SectionCard icon={Car} title={vehicle ? vehicle.reg_no : m("no_vehicle_title")}>
          {vehicle ? (
            <View style={{ gap: space[2] }}>
              <Text tone="foregroundMuted">
                {vehicle.name}
                {vehicle.seats ? ` · ${m("seats", { n: vehicle.seats })}` : ""} · {m("reading", { km: km(vehicle.odometer_km) })}
              </Text>
              {vehicle.ownership === "RENTAL" ? (
                <View style={{ gap: space[2] }}>
                  <DayState duty={duty} starting={dayStarting} ending={dayEnding} />
                  {!duty && !dayStarting ? (
                    <Button icon={Play} onPress={() => setForm({ type: "day-start" })}>
                      {m("day_start")}
                    </Button>
                  ) : null}
                  {duty?.status === "OPEN" && !dayEnding ? (
                    <Button variant="outline" icon={Square} onPress={() => setForm({ type: "day-end" })}>
                      {m("day_end")}
                    </Button>
                  ) : null}
                </View>
              ) : null}
            </View>
          ) : (
            <Text tone="foregroundMuted">{m("no_vehicle")}</Text>
          )}
          {forVehicle ? (
            <View style={{ flexDirection: "row", gap: space[2] }}>
              <Button variant="outline" icon={Fuel} onPress={() => setForm({ type: "fuel" })} style={{ flex: 1 }}>
                {m("fuel")}
              </Button>
              <Button variant="outline" icon={Siren} onPress={() => setForm({ type: "breakdown" })} style={{ flex: 1 }}>
                {m("breakdown")}
              </Button>
            </View>
          ) : null}
        </SectionCard>

        <View style={{ flexDirection: "row", gap: space[2], flexWrap: "wrap" }}>
          <StatusPill tone="brand" icon={CalendarClock} label={m("count_total", { n: counts.total })} />
          {counts.running ? <StatusPill tone="warning" label={m("count_running", { n: counts.running })} /> : null}
          <StatusPill tone="info" label={m("count_left", { n: counts.left })} />
          <StatusPill tone="success" label={m("count_done", { n: counts.done })} />
        </View>

        {/* The trip under way, else the next; all of them on Trips. */}
        {focus ? (
          <TripCard trip={focus} actions={actions} onStep={(type, trip) => setForm({ type, trip })} />
        ) : data ? (
          <SectionCard>
            <Text tone="foregroundMuted" style={{ textAlign: "center", paddingVertical: space[3] }}>
              {counts.total ? m("all_done") : m("none")}
            </Text>
          </SectionCard>
        ) : null}
        {counts.total > (focus ? 1 : 0) ? (
          <Button variant="outline" onPress={() => router.navigate("/driver/trips")}>
            {m("see_trips", { n: counts.total })}
          </Button>
        ) : null}

        {/* This month so far. */}
        {data?.month ? (
          <Pressable accessibilityRole="button" onPress={() => router.push("/driver/pay")}>
            <SectionCard icon={Banknote} title={m("month_pay")} action={m("details")} onAction={() => router.push("/driver/pay")}>
              <Text style={{ fontFamily: fonts.bold, fontSize: 24 }}>{money(data.month.total)}</Text>
              <Text tone="foregroundMuted">
                {driver?.type === "RENTAL" ? m("days_n", { n: data.month.duties }) : m("trips_n", { n: data.month.trips })} · {m("ot", { hours: data.month.ot_hours })} {money(data.month.ot_amount)} · {m("holiday_bill")} {money(data.month.holiday_bill)}
              </Text>
            </SectionCard>
          </Pressable>
        ) : null}

        {driver?.licence_expiry && !licenceSoon ? (
          <View style={{ flexDirection: "row", alignItems: "center", gap: space[2], justifyContent: "center" }}>
            <IdCard size={16} />
            <Text variant="small" tone="foregroundMuted">
              {m("licence_till", { date: `${driver.licence_expiry.slice(8, 10)}/${driver.licence_expiry.slice(5, 7)}/${driver.licence_expiry.slice(0, 4)}` })}
            </Text>
          </View>
        ) : null}
        {busy ? (
          <Text variant="helper" tone="foregroundSubtle" style={{ textAlign: "center" }}>
            {m("loading")}
          </Text>
        ) : null}
      </View>
      <DriverForms form={form} setForm={setForm} vehicle={vehicle} duty={duty} forVehicle={forVehicle} onDone={load} />
    </Screen>
  );
}
