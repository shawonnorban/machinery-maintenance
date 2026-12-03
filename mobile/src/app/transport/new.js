/**
 * Ask for a vehicle from the phone (user, 2026-12-03), the web's New Request
 * in a thumb's reach: the pickup point (written — the last one is kept on
 * the phone), where to (a factory from the list or written), one way or
 * round, the day (today and the next week as chips) and the time (hour,
 * minute, AM/PM — no keyboard), who travels (me, colleagues, guests), the
 * phone the driver calls, and why. It goes straight to the Transport admin.
 */
import { useMemo, useState } from "react";
import { Pressable, View } from "react-native";
import { router } from "expo-router";
import Storage from "expo-sqlite/kv-store";
import { Check, Clock, List, MapPin, Navigation, Search, Send, Truck, UserPlus } from "lucide-react-native";
import { Alert, Button, Card, Chip, Input, Popup, PopupChoice, Screen, Select, Text } from "../../components/ui";
import { PageHero } from "../../components/hero";
import { LoadState, useLoad } from "../../components/manage";
import { clock12 } from "../../../../frontend/src/lib/clock";
import { serverNow } from "../../lib/clock";
import { t } from "../../lib/i18n";
import { useSession } from "../../lib/session";
import { fonts, space } from "../../theme/tokens";
import { useColors } from "../../theme/theme";

const tr = (key, params) => t("mobile", `treq.${key}`, params);

const LAST_PICKUP = "transport.last_pickup";
const DAYS = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
const HOURS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];
const MINUTES = ["00", "05", "10", "15", "20", "25", "30", "35", "40", "45", "50", "55"];
const pad = (n) => String(n).padStart(2, "0");

/** Today and the next six days, Dhaka's. */
function nextDays() {
  const base = new Date(serverNow().getTime() + 6 * 3600000);
  return Array.from({ length: 7 }, (_, i) => {
    const d = new Date(base.getTime() + i * 86400000);
    const iso = d.toISOString().slice(0, 10);
    return { iso, label: i === 0 ? tr("today") : i === 1 ? tr("tomorrow") : `${DAYS[d.getUTCDay()]} ${iso.slice(8, 10)}/${iso.slice(5, 7)}` };
  });
}

/** Four to a row, every cell the same width. */
function Grid({ children }) {
  return <View style={{ flexDirection: "row", flexWrap: "wrap", gap: space[2] }}>{children}</View>;
}

/** One hour, minute or AM / PM: a tile, blue when chosen. */
function TimeCell({ label, sub, on, onPress, wide = false }) {
  const colors = useColors();

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ selected: on }}
      accessibilityLabel={label}
      onPress={onPress}
      style={({ pressed }) => ({
        ...(wide ? { flex: 1 } : { width: "22.8%" }),
        minHeight: wide ? 52 : 46,
        alignItems: "center",
        justifyContent: "center",
        borderRadius: 12,
        borderWidth: 1,
        borderColor: on ? colors.brand : colors.border,
        backgroundColor: on ? colors.brand : pressed ? colors.surfaceMuted : colors.surface,
      })}
    >
      <Text style={{ fontFamily: fonts.bold, fontSize: wide ? 17 : 16, color: on ? "#ffffff" : colors.foreground }}>{label}</Text>
      {sub ? <Text style={{ fontSize: 11, color: on ? "#ffffffcc" : colors.foregroundMuted }}>{sub}</Text> : null}
    </Pressable>
  );
}

/** A searchable list for a long one (colleagues): only the first 40 matches are drawn, so it stays quick. */
function FindPopup({ open, onClose, title, items, onPick }) {
  const [find, setFind] = useState("");
  const needle = find.trim().toLowerCase();
  const shown = useMemo(() => (needle ? items.filter((i) => `${i.name} ${i.sub ?? ""}`.toLowerCase().includes(needle)) : items).slice(0, 40), [items, needle]);

  return (
    <Popup open={open} onClose={onClose} title={title} icon={Search}>
      <Input icon={Search} value={find} onChangeText={setFind} placeholder={tr("pick_person")} autoFocus />
      {shown.map((i) => (
        <PopupChoice
          key={i.id}
          label={i.name}
          sub={i.sub}
          onPress={() => {
            onPick(i);
            setFind("");
            onClose();
          }}
        />
      ))}
    </Popup>
  );
}

export default function NewTransportRequest() {
  const { session, call } = useSession();
  const colors = useColors();
  const options = useLoad("/transport/options", []);
  const days = useMemo(nextDays, []);
  const myCode = session?.me?.user?.employee?.code ?? null;
  const [from, setFrom] = useState(() => {
    try {
      return Storage.getItemSync(LAST_PICKUP) ?? "";
    } catch {
      return "";
    }
  });
  // Where to (user, 2026-12-03: "লেখা যায় না"): typed, with the matching places under it to tap.
  const [toText, setToText] = useState("");
  const [toId, setToId] = useState(null);
  const [toOpen, setToOpen] = useState(false);
  const [kind, setKind] = useState("ONE_WAY");
  const [day, setDay] = useState(days[0].iso);
  const [time, setTime] = useState(null); // { h: 1–12, m: "00", pm }
  const [timeOpen, setTimeOpen] = useState(false);
  const [draft, setDraft] = useState({ h: 9, m: "00", pm: false });
  const draftLabel = clock12(`${pad((draft.h % 12) + (draft.pm ? 12 : 0))}:${draft.m}`);
  const [me, setMe] = useState(true);
  const [people, setPeople] = useState([]);
  const [peopleOpen, setPeopleOpen] = useState(false);
  const [guests, setGuests] = useState("");
  const [phone, setPhone] = useState("");
  const [purpose, setPurpose] = useState("");
  const [remarks, setRemarks] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  const employees = useMemo(
    () => (options.data?.employees ?? []).map((e) => ({ id: e.id, code: e.code, name: e.name, sub: [e.code, e.designation].filter(Boolean).join(" · ") })),
    [options.data],
  );
  const mine = employees.find((e) => e.code && e.code === myCode) ?? null;
  const destinations = options.data?.destinations ?? [];
  const needle = toText.trim().toLowerCase();
  // Typing: the places that match (up to 5); empty: the first few (the factories) as quick picks.
  const toMatches = toId ? [] : needle ? destinations.filter((d) => d.name.toLowerCase().includes(needle)).slice(0, 5) : destinations.slice(0, 4);
  const typeTo = (value) => {
    setToText(value);
    const exact = destinations.find((d) => d.name.toLowerCase() === value.trim().toLowerCase());
    setToId(exact?.id ?? null);
  };
  const h24 = time ? (time.h % 12) + (time.pm ? 12 : 0) : null;
  const timeLabel = time ? clock12(`${pad(h24)}:${time.m}`) : null;

  const submit = async () => {
    const guestCount = Number.parseInt(guests || "0", 10) || 0;
    const ids = people.map((p) => p.id);
    const problem = !from.trim()
      ? tr("need_from")
      : !toText.trim()
        ? tr("need_to")
        : !time
          ? tr("need_time")
          : ids.length === 0 && guestCount === 0 && !me
            ? tr("need_who")
            : !purpose.trim()
              ? tr("need_purpose")
              : null;
    if (problem) {
      setError(problem);
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const made = await call("/transport/requests", {
        method: "POST",
        deadline: 30000,
        body: {
          from_place: from.trim(),
          ...(toId ? { to_destination_id: toId } : { to_place: toText.trim() }),
          trip_kind: kind,
          depart_date: day,
          depart_time: `${pad(h24)}:${time.m}`,
          passenger_ids: ids.join(","),
          with_me: me,
          extra_passengers: guestCount,
          ...(phone.trim() ? { contact_phone: phone.trim() } : {}),
          purpose: purpose.trim(),
          ...(remarks.trim() ? { remarks: remarks.trim() } : {}),
        },
      });
      try {
        Storage.setItemSync(LAST_PICKUP, from.trim());
      } catch {
        // Only a convenience.
      }
      // Back to the list underneath (not a second one on the stack), which shows what was sent.
      router.dismissTo({ pathname: "/transport", params: { made: made.request_no } });
    } catch (caught) {
      setError(caught.status === 0 ? t("mobile", "drv.no_network") : caught.errors ? (Object.values(caught.errors)[0]?.[0] ?? caught.message) : caught.message);
      setBusy(false);
    }
  };

  return (
    <Screen bleed header={<PageHero title={tr("new_title")} icon={Truck} onBack={() => router.back()} backLabel={t("mobile", "back")} />}>
      <LoadState {...options} />
      {error ? <Alert>{error}</Alert> : null}
      <Card>
        <Input label={`${tr("from")} *`} icon={MapPin} value={from} onChangeText={setFrom} hint={tr("from_hint")} />
        <View style={{ gap: space[2] }}>
          <Input label={`${tr("to")} *`} icon={Navigation} value={toText} onChangeText={typeTo} placeholder={tr("to_type")} hint={!toId && toText.trim() && toMatches.length === 0 ? tr("to_new_place") : undefined} />
          {toMatches.length ? (
            <View style={{ flexDirection: "row", flexWrap: "wrap", gap: space[2] }}>
              {toMatches.map((d) => (
                <Chip
                  key={d.id}
                  onPress={() => {
                    setToText(d.name);
                    setToId(d.id);
                  }}
                >
                  {d.name}
                </Chip>
              ))}
            </View>
          ) : null}
          <Pressable accessibilityRole="button" onPress={() => setToOpen(true)} hitSlop={6} style={{ flexDirection: "row", alignItems: "center", gap: space[1.5], alignSelf: "flex-start", minHeight: 32 }}>
            <List size={15} color={colors.brand} />
            <Text style={{ color: colors.brand, fontFamily: fonts.semibold, fontSize: 13 }}>{tr("to_all")}</Text>
          </Pressable>
        </View>
        <View style={{ gap: space[2] }}>
          <Text variant="label" tone="foregroundMuted">
            {tr("kind")}
          </Text>
          <View style={{ flexDirection: "row", gap: space[2] }}>
            <Chip on={kind === "ONE_WAY"} onPress={() => setKind("ONE_WAY")}>
              {tr("kind_one")}
            </Chip>
            <Chip on={kind === "ROUND"} onPress={() => setKind("ROUND")}>
              {tr("kind_round")}
            </Chip>
          </View>
        </View>
        <View style={{ gap: space[2] }}>
          <Text variant="label" tone="foregroundMuted">
            {tr("date")} *
          </Text>
          <View style={{ flexDirection: "row", flexWrap: "wrap", gap: space[2] }}>
            {days.map((d) => (
              <Chip key={d.iso} on={day === d.iso} onPress={() => setDay(d.iso)}>
                {d.label}
              </Chip>
            ))}
          </View>
        </View>
        <Select
          label={`${tr("time")} *`}
          value={timeLabel}
          placeholder={tr("time_pick")}
          onPress={() => {
            setDraft(time ?? { h: 9, m: "00", pm: false });
            setTimeOpen(true);
          }}
        />
      </Card>

      <Card>
        <Text variant="label" tone="foregroundMuted">
          {tr("who")} *
        </Text>
        <View style={{ flexDirection: "row", flexWrap: "wrap", gap: space[2] }}>
          <Chip on={me} onPress={() => setMe(!me)}>
            {tr("me")}
          </Chip>
          {people.map((p) => (
            <Chip key={p.id} on onPress={() => setPeople(people.filter((x) => x.id !== p.id))}>
              {`${p.name}  ✕`}
            </Chip>
          ))}
        </View>
        <Button variant="outline" icon={UserPlus} onPress={() => setPeopleOpen(true)} disabled={!employees.length}>
          {tr("add_person")}
        </Button>
        <Input label={tr("guests")} value={guests} onChangeText={(v) => setGuests(v.replace(/[^0-9]/g, ""))} keyboardType="number-pad" />
        <Input label={tr("phone")} value={phone} onChangeText={setPhone} keyboardType="phone-pad" hint={tr("phone_hint")} />
        <Input label={`${tr("purpose")} *`} value={purpose} onChangeText={setPurpose} multiline />
        <Input label={tr("remarks")} value={remarks} onChangeText={setRemarks} multiline />
      </Card>

      <Button icon={Send} onPress={submit} loading={busy} disabled={!options.data}>
        {tr("send")}
      </Button>

      {/* Where to: the factories and places, or written. */}
      <Popup open={toOpen} onClose={() => setToOpen(false)} title={tr("to")} icon={MapPin}>
        {destinations.map((d) => (
          <PopupChoice
            key={d.id}
            label={d.name}
            sub={d.distance_km ? `${d.distance_km} km` : undefined}
            on={toId === d.id}
            onPress={() => {
              setToText(d.name);
              setToId(d.id);
              setToOpen(false);
            }}
          />
        ))}
      </Popup>

      {/* The time (redesigned, user 2026-12-03): the time large on top, AM / PM, then the hours and the minutes as even grids. */}
      <Popup
        open={timeOpen}
        onClose={() => setTimeOpen(false)}
        title={tr("time")}
        icon={Clock}
        footer={
          <Button
            icon={Check}
            style={{ flex: 1 }}
            onPress={() => {
              setTime(draft);
              setTimeOpen(false);
            }}
          >
            {tr("done")}
          </Button>
        }
      >
        <View style={{ alignItems: "center", paddingVertical: space[3], borderRadius: 16, backgroundColor: colors.brandSubtle }}>
          <Text style={{ fontFamily: fonts.bold, fontSize: 40, lineHeight: 48, color: colors.brand }}>{draftLabel}</Text>
          <Text variant="small" tone="foregroundMuted">
            {days.find((d) => d.iso === day)?.label}
          </Text>
        </View>
        <View style={{ flexDirection: "row", gap: space[2] }}>
          {[false, true].map((pm) => (
            <TimeCell key={String(pm)} on={draft.pm === pm} onPress={() => setDraft({ ...draft, pm })} label={pm ? "PM" : "AM"} sub={pm ? tr("pm_hint") : tr("am_hint")} wide />
          ))}
        </View>
        <Text variant="label" tone="foregroundMuted">
          {tr("hour")}
        </Text>
        <Grid>
          {HOURS.map((h) => (
            <TimeCell key={h} on={draft.h === h} onPress={() => setDraft({ ...draft, h })} label={String(h)} />
          ))}
        </Grid>
        <Text variant="label" tone="foregroundMuted">
          {tr("minute")}
        </Text>
        <Grid>
          {MINUTES.map((m) => (
            <TimeCell key={m} on={draft.m === m} onPress={() => setDraft({ ...draft, m })} label={`:${m}`} />
          ))}
        </Grid>
      </Popup>

      <FindPopup open={peopleOpen} onClose={() => setPeopleOpen(false)} title={tr("pick_person")} items={employees.filter((e) => e.id !== mine?.id && !people.some((p) => p.id === e.id))} onPick={(p) => setPeople([...people, p])} />
    </Screen>
  );
}
