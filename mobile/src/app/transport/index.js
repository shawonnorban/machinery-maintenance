/**
 * An employee's transport requests (user, 2026-12-03: "এপ থেকে এমপ্লই রা
 * ট্রান্সপোর্টের রিকুয়েস্ট করবে"): the open ones first — each with where it
 * stands (asked → vehicle given → driver accepted → on the way → done), the
 * vehicle, the driver and his phone — and the earlier ones. A request is
 * cancelled from here until its trip starts. While one is open the list asks
 * again every half minute, only while the screen is in front.
 */
import { useCallback, useEffect, useMemo, useState } from "react";
import { Alert as Ask, Linking, Pressable, View } from "react-native";
import { router, useFocusEffect, useLocalSearchParams } from "expo-router";
import { CalendarClock, Car, MapPin, Phone, Plus, Truck, Users, XCircle } from "lucide-react-native";
import { Alert, Button, Screen, Segmented, Text } from "../../components/ui";
import { PageHero, SectionCard, StatusPill } from "../../components/hero";
import { clock12 } from "../../../../frontend/src/lib/clock";
import { t } from "../../lib/i18n";
import { useSession } from "../../lib/session";
import { fonts, space } from "../../theme/tokens";
import { useColors } from "../../theme/theme";

const tr = (key, params) => t("mobile", `treq.${key}`, params);
const OPEN = ["PENDING", "ASSIGNED", "IN_PROGRESS"];
const TONES = { PENDING: "warning", ASSIGNED: "info", ACCEPTED: "brand", IN_PROGRESS: "warning", COMPLETED: "success", REJECTED: "danger", CANCELLED: "neutral", NO_SHOW: "neutral" };
const when = (at) => (at ? `${at.slice(8, 10)}/${at.slice(5, 7)}/${at.slice(0, 4)} · ${clock12(at.slice(11, 16))}` : "—");
/** Where a request stands, the driver's acceptance counted. */
const stepOf = (r) => (r.status === "ASSIGNED" && r.accepted_at ? "ACCEPTED" : r.status);

function Progress({ request }) {
  const colors = useColors();
  const s = stepOf(request);
  const reached = { PENDING: 1, ASSIGNED: 2, ACCEPTED: 3, IN_PROGRESS: 4, COMPLETED: 5 }[s] ?? 0;
  if (!reached) return null;
  const names = ["asked", "vehicle", "accepted", "going", "done"];

  return (
    <View style={{ flexDirection: "row", alignItems: "flex-start" }}>
      {names.map((n, i) => {
        const on = i < reached;
        return (
          <View key={n} style={{ flex: 1, alignItems: "center", gap: 4 }}>
            <View style={{ flexDirection: "row", alignItems: "center", width: "100%" }}>
              <View style={{ flex: 1, height: 2, backgroundColor: i === 0 ? "transparent" : on ? colors.brand : colors.border }} />
              <View style={{ width: 14, height: 14, borderRadius: 7, backgroundColor: on ? colors.brand : colors.surface, borderWidth: 2, borderColor: on ? colors.brand : colors.borderStrong }} />
              <View style={{ flex: 1, height: 2, backgroundColor: i === names.length - 1 ? "transparent" : i + 1 < reached ? colors.brand : colors.border }} />
            </View>
            <Text style={{ fontSize: 10.5, color: on ? colors.brand : colors.foregroundSubtle, fontFamily: on ? fonts.semibold : fonts.medium }} numberOfLines={1}>
              {tr(`steps.${n}`)}
            </Text>
          </View>
        );
      })}
    </View>
  );
}

function RequestCard({ request, onCancel, busy }) {
  const colors = useColors();
  const s = stepOf(request);
  const names = request.passenger_names?.length ? request.passenger_names.join(", ") : request.requested_by;

  return (
    <SectionCard style={s === "IN_PROGRESS" ? { borderWidth: 2, borderColor: colors.warning } : null}>
      <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
        <Text style={{ flex: 1, fontFamily: fonts.bold, fontSize: 15 }}>{request.request_no}</Text>
        <StatusPill tone={TONES[s] ?? "brand"} size="sm" label={tr(`step.${s}`)} />
      </View>
      <Progress request={request} />
      <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
        <MapPin size={16} color={colors.brand} />
        <Text style={{ flex: 1, fontFamily: fonts.semibold }} numberOfLines={3}>
          {request.route}
        </Text>
      </View>
      <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
        <CalendarClock size={16} color={colors.foregroundMuted} />
        <Text tone="foregroundMuted">
          {when(request.depart_at)} · {request.trip_kind === "ROUND" ? tr("kind_round") : tr("kind_one")}
        </Text>
      </View>
      <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
        <Users size={16} color={colors.foregroundMuted} />
        <Text tone="foregroundMuted" style={{ flex: 1 }} numberOfLines={2}>
          {tr("people", { n: request.passengers })}
          {names ? ` · ${names}` : ""}
        </Text>
      </View>
      {request.driver ? (
        <View style={{ gap: 2, paddingTop: space[2], borderTopWidth: 1, borderTopColor: colors.border }}>
          <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
            <Car size={16} color={colors.brand} />
            <Text style={{ flex: 1, fontFamily: fonts.semibold }} numberOfLines={1}>
              {request.reg_no}
              {request.vehicle ? ` · ${request.vehicle}` : ""}
            </Text>
          </View>
          <Text tone="foregroundMuted">
            {tr("driver")}: {request.driver}
          </Text>
          {request.driver_phone && OPEN.includes(request.status) ? (
            <Pressable accessibilityRole="button" accessibilityLabel={tr("call_driver", { phone: request.driver_phone })} onPress={() => Linking.openURL(`tel:${request.driver_phone}`)} hitSlop={6} style={{ flexDirection: "row", alignItems: "center", gap: space[2], alignSelf: "flex-start", minHeight: 40 }}>
              <Phone size={18} color={colors.brand} />
              <Text style={{ color: colors.brand, fontFamily: fonts.semibold }}>{request.driver_phone}</Text>
            </Pressable>
          ) : null}
        </View>
      ) : null}
      {request.reason && (request.status === "REJECTED" || request.status === "CANCELLED") ? (
        <Text variant="small" tone="danger">
          {tr("reason", { reason: request.reason })}
        </Text>
      ) : null}
      {request.status === "PENDING" || request.status === "ASSIGNED" ? (
        <Button variant="outline" icon={XCircle} onPress={() => onCancel(request)} loading={busy}>
          {tr("cancel")}
        </Button>
      ) : null}
    </SectionCard>
  );
}

export default function MyTransport() {
  const { call } = useSession();
  const { made } = useLocalSearchParams();
  const [rows, setRows] = useState(null);
  const [error, setError] = useState(null);
  const [show, setShow] = useState("open");
  const [busy, setBusy] = useState(null);

  const load = useCallback(async () => {
    try {
      setRows(await call("/transport/requests?scope=mine"));
      setError(null);
    } catch (caught) {
      setError(caught.message);
    }
  }, [call]);

  // Asked on coming to the screen, then every 30 s while something is open and the screen is in front.
  const anyOpen = (rows ?? []).some((r) => OPEN.includes(r.status));
  useFocusEffect(
    useCallback(() => {
      load();
      if (!anyOpen) return undefined;
      const timer = setInterval(load, 30000);

      return () => clearInterval(timer);
    }, [load, anyOpen]),
  );
  useEffect(() => {
    if (!made) return;
    setShow("open");
    load();
  }, [made, load]);

  const shown = useMemo(() => {
    const all = rows ?? [];
    return show === "open" ? all.filter((r) => OPEN.includes(r.status)) : all.filter((r) => !OPEN.includes(r.status)).sort((a, b) => (b.depart_at ?? "").localeCompare(a.depart_at ?? ""));
  }, [rows, show]);

  const cancel = (r) =>
    Ask.alert(tr("cancel_ask", { no: r.request_no }), undefined, [
      { text: tr("keep"), style: "cancel" },
      {
        text: tr("cancel_yes"),
        style: "destructive",
        onPress: async () => {
          setBusy(r.request_no);
          try {
            await call(`/transport/requests/${encodeURIComponent(r.request_no)}/cancel`, { method: "POST", body: {} });
            await load();
          } catch (caught) {
            setError(caught.message);
          } finally {
            setBusy(null);
          }
        },
      },
    ]);

  return (
    <Screen bleed header={<PageHero title={tr("title")} icon={Truck} onBack={() => router.back()} backLabel={t("mobile", "back")} />}>
      <View style={{ gap: space[3] }}>
        {made ? <Alert tone="success">{tr("made", { no: made })}</Alert> : null}
        {error ? <Alert>{error}</Alert> : null}
        <Button icon={Plus} onPress={() => router.push("/transport/new")}>
          {tr("new")}
        </Button>
        <Segmented
          value={show}
          onChange={setShow}
          options={[
            { value: "open", label: tr("seg.open") },
            { value: "past", label: tr("seg.past") },
          ]}
        />
        {shown.map((r) => (
          <RequestCard key={r.request_no} request={r} onCancel={cancel} busy={busy === r.request_no} />
        ))}
        {!rows && !error ? (
          <Text tone="foregroundMuted" style={{ textAlign: "center", paddingVertical: space[6] }}>
            {t("mobile", "mgr.loading")}
          </Text>
        ) : null}
        {rows && shown.length === 0 ? (
          <Text tone="foregroundMuted" style={{ textAlign: "center", paddingVertical: space[6] }}>
            {show === "open" ? tr("empty_open") : tr("empty_past")}
          </Text>
        ) : null}
      </View>
    </Screen>
  );
}
