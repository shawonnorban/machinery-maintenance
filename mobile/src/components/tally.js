/**
 * The tally's pieces (AnnotechERP 37, phase 2): four enormous buttons a QC
 * hits without aiming, the running figures, a sheet that rises from the
 * bottom for defects and jobs, and the line that says what is still to send.
 */
import { Children, isValidElement, useEffect, useState } from "react";
import { Pressable, View } from "react-native";
import { router } from "expo-router";
import { Check, CheckCircle2, Search, CloudOff, CloudUpload, ShieldAlert, TriangleAlert, Wrench, XCircle } from "lucide-react-native";
import { useSafeAreaInsets } from "react-native-safe-area-context";
import { Input, Popup, Text } from "./ui";
import { t } from "../lib/i18n";
import { syncTaps, useTaps } from "../lib/taps";
import { timeOf } from "../lib/clock";
import { fonts, radius, space } from "../theme/tokens";
import { shadow, useColors } from "../theme/theme";

const m = (key, params) => t("mobile", `tally.${key}`, params);
const q = (key, params) => t("qtally", key, params);

export const ACTIONS = [
  { key: "RFT", icon: CheckCircle2, tone: "success" },
  { key: "DEFECT", icon: ShieldAlert, tone: "warning" },
  { key: "RECTIFY", icon: Wrench, tone: "info" },
  { key: "REJECT", icon: XCircle, tone: "danger" },
];

export const num = (n) => (n === null || n === undefined ? "—" : Number(n).toLocaleString("en-US"));
export const pct = (n) => (n === null || n === undefined ? "—" : `${Number(n).toFixed(1)}%`);

/** One of the four. Pressed in, it darkens and the count moves at once. */
export function TapButton({ action, count, onPress, flash = false, disabled = false }) {
  const colors = useColors();
  const { icon: Icon, tone } = ACTIONS.find((a) => a.key === action);
  const bg = colors[tone];

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={`${q(`action.${action}`)} ${num(count)}`}
      disabled={disabled}
      onPress={onPress}
      style={({ pressed }) => [
        { flex: 1, minHeight: 148, borderRadius: radius.lg, backgroundColor: bg, alignItems: "center", justifyContent: "center", gap: space[1], padding: space[3], opacity: disabled ? 0.45 : pressed ? 0.8 : 1 },
        flash ? { borderWidth: 4, borderColor: colors.foreground } : null,
        shadow(colors),
      ]}
    >
      <Icon size={34} color="#ffffff" />
      <Text variant="sectionTitle" style={{ color: "#ffffff" }}>
        {q(`action.${action}`)}
      </Text>
      <Text style={{ color: "#ffffff", fontSize: 34, lineHeight: 40, fontWeight: "800", fontVariant: ["tabular-nums"] }}>{num(count)}</Text>
      <Text variant="small" style={{ color: "#ffffff", opacity: 0.9 }} numberOfLines={1}>
        {q(`action_hint.${action}`)}
      </Text>
    </Pressable>
  );
}

/** A figure and its name. */
export function Stat({ label, value, tone = "foreground", sub }) {
  const colors = useColors();

  return (
    <View style={{ flexBasis: "31%", flexGrow: 1, backgroundColor: colors.surface, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, paddingVertical: space[2], paddingHorizontal: space[3] }}>
      <Text variant="small" tone="foregroundMuted" numberOfLines={1}>
        {label}
      </Text>
      <Text variant="figure" tone={tone} style={{ fontSize: 22, lineHeight: 28 }} numberOfLines={1} adjustsFontSizeToFit>
        {value}
      </Text>
      {sub ? (
        <Text variant="small" tone="foregroundMuted" numberOfLines={1}>
          {sub}
        </Text>
      ) : null}
    </View>
  );
}

/**
 * A message over the screen, top middle, gone in a few seconds. Never in the
 * page: a line pushed in above the buttons moves them under a thumb already
 * on its way down (the PIN pad's lesson in phase 1).
 */
export function Toast({ notice, onClose }) {
  const colors = useColors();
  const insets = useSafeAreaInsets();

  // Gone by itself after a few seconds.
  useEffect(() => {
    if (!notice) return undefined;
    const timer = setTimeout(onClose, 4000);

    return () => clearTimeout(timer);
  }, [notice]);

  if (!notice) return null;
  const [bg, fg] = { danger: [colors.danger, "#ffffff"], warning: [colors.warning, "#ffffff"], success: [colors.success, "#ffffff"] }[notice.tone] ?? [colors.foreground, colors.background];

  return (
    <View pointerEvents="box-none" style={{ position: "absolute", top: insets.top + 64, left: space[4], right: space[4], alignItems: "center" }}>
      <Pressable accessibilityRole="alert" onPress={onClose} style={[{ maxWidth: 480, width: "100%", backgroundColor: bg, borderRadius: radius.md, paddingVertical: space[3], paddingHorizontal: space[4] }, shadow(colors, "md")]}>
        <Text variant="label" style={{ color: fg, textAlign: "center" }}>
          {notice.text}
        </Text>
      </Pressable>
    </View>
  );
}

/**
 * A popup in the middle of the screen (user, 2026-11-27: every dropdown and
 * every detail as a modal, designed): defects, jobs, a factory, a day, a
 * notification — the app's one Popup, with `icon` for its header.
 */
export function Sheet({ open, onClose, title, hint, children, footer, icon, tone, searchable = false }) {
  const [find, setFind] = useState("");
  const needle = find.trim().toLowerCase();
  const rows = Children.toArray(children);
  // A pick list is searched (user, 2026-11-29): a row stays when any of its words matches.
  const shown = searchable && needle ? rows.filter((row) => textOf(row).toLowerCase().includes(needle)) : rows;

  useEffect(() => {
    if (!open) setFind("");
  }, [open]);

  return (
    <Popup open={open} onClose={onClose} title={title} hint={hint} footer={footer} icon={icon} tone={tone} closeLabel={m("close")}>
      {searchable ? <Input icon={Search} value={find} onChangeText={setFind} placeholder={m("find")} autoCorrect={false} autoCapitalize="none" /> : null}
      {shown}
      {searchable && needle && shown.length === 0 ? <Text style={{ textAlign: "center", paddingVertical: space[3] }}>{t("mobile", "mach.nothing_found")}</Text> : null}
    </Popup>
  );
}

/** Every word a row shows (its title, details, label, children), for the search. */
function textOf(node) {
  if (node === null || node === undefined || typeof node === "boolean") return "";
  if (typeof node === "string" || typeof node === "number") return String(node);
  if (Array.isArray(node)) return node.map(textOf).join(" ");
  if (!isValidElement(node)) return "";
  const p = node.props ?? {};
  return [p.title, p.sub, p.label, p.jobNo, p.details, p.badge?.text, p.searchText, p.children].map(textOf).join(" ");
}

/**
 * A row of a pick list (user, 2026-11-29, with a picture of the bundle list:
 * plain white rows with a thin border, the first line the name, the second
 * the details — not greyed out — and job and bundle numbers bold). `title`
 * may hold <B> parts; an optional coloured mark on the left (`lead`:
 * {text, color}) and a badge on the right (`badge`: {text, tone}) stay for
 * the lists that are not jobs; the chosen one tinted with a tick.
 */
export function Option({ title, sub, on = false, onPress, tone = "brand", style, lead, badge, muted = false }) {
  const colors = useColors();
  const badgeTone = badge?.tone ?? "neutral";
  const ink = colors.heading ?? colors.foreground;

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ selected: on }}
      onPress={onPress}
      style={({ pressed }) => [
        { minHeight: 48, borderRadius: 10, borderWidth: on ? 1.5 : 1, borderColor: on ? colors[tone] : colors.border, backgroundColor: on ? colors[`${tone}Subtle`] : pressed ? colors.surfaceMuted : colors.surface, paddingHorizontal: space[3], paddingVertical: 9, justifyContent: "center", opacity: muted ? 0.6 : 1 },
        style,
      ]}
    >
      <View style={{ flexDirection: "row", alignItems: "center", gap: space[3] }}>
        {lead ? (
          <View style={{ width: 38, height: 38, borderRadius: 11, backgroundColor: `${lead.color ?? colors.brand}1f`, borderWidth: 1, borderColor: `${lead.color ?? colors.brand}55`, alignItems: "center", justifyContent: "center" }}>
            <Text style={{ fontFamily: fonts.bold, fontSize: 12, color: lead.color ?? colors.brand }} numberOfLines={1}>
              {lead.text}
            </Text>
          </View>
        ) : null}
        <View style={{ flex: 1, minWidth: 0, gap: 2 }}>
          <Text style={{ fontFamily: fonts.regular, fontSize: 14.5, lineHeight: 20, color: on ? colors[tone] : ink }} numberOfLines={2}>
            {title}
          </Text>
          {sub ? (
            <Text style={{ fontFamily: fonts.regular, fontSize: 13, lineHeight: 18, color: on ? colors[tone] : ink }} numberOfLines={2}>
              {sub}
            </Text>
          ) : null}
        </View>
        {badge ? (
          <View style={{ paddingHorizontal: 8, paddingVertical: 3, borderRadius: 99, backgroundColor: colors[`${badgeTone}Subtle`] ?? colors.surfaceMuted }}>
            <Text style={{ fontFamily: fonts.semibold, fontSize: 11, color: colors[badgeTone] ?? colors.foreground }} numberOfLines={1}>
              {badge.text}
            </Text>
          </View>
        ) : null}
        {on ? (
          <View style={{ width: 20, height: 20, borderRadius: 10, backgroundColor: colors[tone], alignItems: "center", justifyContent: "center" }}>
            <Check size={12} color="#ffffff" strokeWidth={3} />
          </View>
        ) : null}
      </View>
    </Pressable>
  );
}

/** A bold part of an Option's line: a job number, a bundle number. */
export function B({ children }) {
  return <Text style={{ fontFamily: fonts.bold }}>{children}</Text>;
}

/** "26DAL00105 · Zara · Tee" with the job number bold, for a chosen-job field. */
export function jobLine(label) {
  const [no, ...rest] = String(label ?? "").split(" · ");
  return (
    <>
      <B>{no}</B>
      {rest.length ? ` · ${rest.join(" · ")}` : ""}
    </>
  );
}

const JOB_TINTS = ["#2563EB", "#16A34A", "#D97706", "#9333EA", "#DB2777", "#0891B2", "#DC2626", "#4F46E5", "#059669", "#C2410C"];

/** A job's own colour, the same wherever it is listed. */
export function jobColor(jobNo) {
  let h = 0;
  for (const ch of String(jobNo ?? "")) h = (h * 31 + ch.charCodeAt(0)) >>> 0;
  return JOB_TINTS[h % JOB_TINTS.length];
}

/**
 * A job in a pick list, as the bundle rows: the job number bold (and the
 * style after it), buyer · colour · what else under it — the target or the
 * stage as plain words, not a badge. `label` may be "26DAL00105 · Zara · Tee …".
 */
export function JobOption({ jobNo, label, details, sub, badge, style: _s, ...props }) {
  const no = jobNo ?? String(label ?? "").split(" · ")[0];
  const rest = details ?? String(label ?? "").split(" · ").slice(1).join(" · ");
  const more = [rest, badge?.text, sub].filter(Boolean).join(" · ");

  return <Option title={<B>{no}</B>} sub={more || undefined} style={_s} {...props} />;
}

/** What is still on the phone, what was refused, and the phone's own fault if sending stopped. */
export function SyncBar({ offline = false }) {
  const colors = useColors();
  const { waiting, refused, sending, error, lastSentAt } = useTaps();
  const status = sending ? m("sending") : waiting ? m("waiting", { n: waiting }) : lastSentAt ? m("last_sent", { time: timeOf(new Date(lastSentAt).toISOString()) }) : m("all_sent");

  return (
    <View style={{ gap: space[2] }}>
      {error ? (
        <View style={{ flexDirection: "row", gap: space[2], alignItems: "center", backgroundColor: colors.dangerSubtle, borderRadius: radius.md, padding: space[3] }}>
          <TriangleAlert size={18} color={colors.danger} />
          <Text variant="small" tone="danger" style={{ flex: 1 }}>
            {m("phone_error", { msg: error })}
          </Text>
        </View>
      ) : null}
      <View style={{ flexDirection: "row", gap: space[2] }}>
        <Pressable
          accessibilityRole="button"
          onPress={() => syncTaps({ now: true }).catch(() => {})}
          style={{ flex: 1, minHeight: 44, flexDirection: "row", alignItems: "center", gap: space[2], paddingHorizontal: space[3], borderRadius: radius.md, borderWidth: 1, borderColor: waiting || offline ? colors.warning : colors.border, backgroundColor: waiting || offline ? colors.warningSubtle : colors.surface }}
        >
          {waiting || offline ? <CloudOff size={18} color={colors.warning} /> : <CloudUpload size={18} color={colors.success} />}
          <Text variant="small" tone={waiting || offline ? "warning" : "foregroundMuted"} numberOfLines={1} style={{ flex: 1 }}>
            {offline ? `${t("mobile", "home.offline")} · ${status}` : status}
          </Text>
        </Pressable>
        {refused ? (
          <Pressable
            accessibilityRole="button"
            onPress={() => router.push("/refused")}
            style={{ minHeight: 44, flexDirection: "row", alignItems: "center", gap: space[2], paddingHorizontal: space[3], borderRadius: radius.md, borderWidth: 1, borderColor: colors.danger, backgroundColor: colors.dangerSubtle }}
          >
            <XCircle size={18} color={colors.danger} />
            <Text variant="small" tone="danger">
              {m("refused", { n: refused })}
            </Text>
          </Pressable>
        ) : null}
      </View>
    </View>
  );
}
