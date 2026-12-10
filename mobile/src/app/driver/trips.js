/**
 * A driver's Trips (Transport step 4; user, 2026-12-02): today's, the coming
 * week's and the last two weeks', each with whom to pick up, the phone to
 * call, its start and end and road expenses. Cards are memoised, so a
 * fortnight's list redraws only what changed.
 */
import { useCallback, useMemo, useState } from "react";
import { View } from "react-native";
import { Alert, Screen, Segmented, Text } from "../../components/ui";
import { PageHero } from "../../components/hero";
import { DriverForms, Stale, TripCard, Waiting, m, useDriverData, useWatchQueue } from "../../components/driver-ui";
import { useActions } from "../../lib/driver-queue";
import { useSession } from "../../lib/session";
import { space } from "../../theme/tokens";

export default function DriverTrips() {
  const { session, online } = useSession();
  const actions = useActions();
  const { data, error, load } = useDriverData("/transport/mobile/trips", "driver.trips", 120000);
  const today = useDriverData("/transport/mobile/today", "driver.today", 300000).data;
  const [show, setShow] = useState("today");
  const [form, setForm] = useState(null);
  useWatchQueue(actions, load);

  const rows = useMemo(() => {
    const all = data?.trips ?? [];
    const day = data?.today ?? "";
    const dayOf = (tr) => (tr.planned_start ?? "").slice(0, 10);
    if (show === "coming") return all.filter((tr) => dayOf(tr) > day).reverse();
    if (show === "past") return all.filter((tr) => dayOf(tr) < day);
    // Today: the one under way first.
    return all.filter((tr) => dayOf(tr) === day || tr.status === "STARTED").sort((a, b) => (a.status === "STARTED" ? -1 : b.status === "STARTED" ? 1 : (a.planned_start ?? "").localeCompare(b.planned_start ?? "")));
  }, [data, show]);
  const onStep = useCallback((type, trip) => setForm({ type, trip }), []);

  if (session?.kind !== "DRIVER") return null;
  const vehicle = today?.vehicle;

  return (
    <Screen bleed tab header={<PageHero title={m("tab.trips")} />}>
      <View style={{ gap: space[3] }}>
        <Stale data={data} online={online} />
        {error ? <Alert>{error}</Alert> : null}
        <Waiting list={actions} />
        <Segmented
          value={show}
          onChange={setShow}
          options={[
            { value: "today", label: m("seg.today") },
            { value: "coming", label: m("seg.coming") },
            { value: "past", label: m("seg.past") },
          ]}
        />
        {rows.map((item) => (
          <TripCard key={item.trip_no} trip={item} actions={actions} onStep={show === "coming" ? null : onStep} showDate={show !== "today"} />
        ))}
        {data && rows.length === 0 ? (
          <Text tone="foregroundMuted" style={{ textAlign: "center", paddingVertical: space[6] }}>
            {m(`empty.${show}`)}
          </Text>
        ) : null}
      </View>
      <DriverForms form={form} setForm={setForm} vehicle={vehicle} duty={today?.duty} forVehicle={vehicle} onDone={load} />
    </Screen>
  );
}
