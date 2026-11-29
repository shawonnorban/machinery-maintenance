/**
 * Home's day across the modules (user, 2026-11-28; the demo picture agreed):
 * "Today at a glance" — a card each for Production, Machines, Orders and
 * Budget — and "Needs attention", what waits for someone now. Each part is
 * read from its module's own API and shown only with the permission that API
 * checks, so nobody meets a refusal.
 */
import { useCallback } from "react";
import { Pressable, View } from "react-native";
import { router, useFocusEffect } from "expo-router";
import { BellRing, ClipboardList, Smartphone, Truck, Wrench } from "lucide-react-native";
import { Text } from "./ui";
import { TileIcon } from "./tile-icon";
import { HomeSection } from "./home-premium";
import { useAccess, useLoad } from "./manage";
import { t } from "../lib/i18n";
import { useSession } from "../lib/session";
import { accents, fonts, space } from "../theme/tokens";
import { shadow, useColors } from "../theme/theme";

const hm = (key, params) => t("mobile", `home.${key}`, params);
const n0 = (v) => Number(v ?? 0).toLocaleString("en-US");
const money = (v) => {
  const n = Number(v ?? 0);
  return n >= 1e6 ? `$${(n / 1e6).toFixed(2)}M` : n >= 1e3 ? `$${(n / 1e3).toFixed(1)}K` : `$${n.toFixed(0)}`;
};

export function TodayGlance() {
  const { session } = useSession();
  const access = useAccess();
  const perms = session?.permissions ?? [];
  const has = (p) => perms.includes(p);
  const all = has("qtally.view");
  const sections = access.map((a) => a.section);
  const managed = access.filter((a) => a.manages).map((a) => a.section);

  // Production: one read for all sections, or one per section a section's own person sees.
  const prodAll = useLoad(all ? "/quality-tally/dashboard" : null);
  const prodC = useLoad(!all && sections.includes("CUTTING") ? "/quality-tally/dashboard?section=CUTTING" : null);
  const prodS = useLoad(!all && sections.includes("SEWING") ? "/quality-tally/dashboard?section=SEWING" : null);
  const prodQ = useLoad(!all && sections.includes("QUALITY") ? "/quality-tally/dashboard?section=QUALITY" : null);
  const assets = useLoad(has("asset.asset.view_any") ? "/assets/counts" : null);
  const breakdowns = useLoad(has("breakdown.breakdown.view_any") ? "/breakdowns/counts" : null);
  const mgmt = useLoad(has("dashboard.management.view") ? "/dashboard/management?days=30" : null);
  const maint = useLoad(has("dashboard.maintenance.view") ? "/dashboard/maintenance?days=30" : null);
  const orders = useLoad(has("ordersummary.view") ? "/order-summary/dashboard" : null);
  const budget = useLoad(has("prebudget.view") || has("prebudget.update") || has("approval.ticket.create") ? "/pre-budget/budgets/cards?per_page=10" : null);
  const challan = useLoad(managed.includes("CUTTING") ? "/quality-tally/cut-challans" : null);
  const revC = useLoad(managed.includes("CUTTING") ? "/quality-tally/review?section=CUTTING" : null);
  const revS = useLoad(managed.includes("SEWING") ? "/quality-tally/review?section=SEWING" : null);
  const revQ = useLoad(managed.includes("QUALITY") ? "/quality-tally/review?section=QUALITY" : null);
  const phones = useLoad(has("qtally.phone.manage") ? "/quality-tally/phones" : null);
  const loads = [prodAll, prodC, prodS, prodQ, assets, breakdowns, mgmt, maint, orders, budget, challan, revC, revS, revQ, phones];

  useFocusEffect(
    useCallback(() => {
      loads.forEach((l) => l.reload());
      // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []),
  );

  // The sections' day, from whichever reads there are.
  const sec = (s) => prodAll.data?.sections?.[s] ?? { CUTTING: prodC, SEWING: prodS, QUALITY: prodQ }[s].data?.sections?.[s] ?? null;
  const parts = ["CUTTING", "SEWING", "QUALITY"].filter((s) => sections.includes(s)).map((s) => ({ s, d: sec(s) }));
  // The headline: what is finished (quality), else the furthest section seen.
  const head = [...parts].reverse().find((p) => p.d) ?? null;

  const cards = [];
  if (parts.length) {
    cards.push(
      <GlanceCard key="prod" image="production" title={hm("g_production")} accent={accents.purple} onPress={() => router.navigate("/production")}>
        <Big value={head?.d ? n0(head.d.pass) : "—"} unit={head?.d?.target ? hm("of_pcs", { n: n0(head.d.target) }) : ""} />
        <View style={{ gap: 4, marginTop: 6 }}>
          {parts.map(({ s, d }) => (
            <MiniBar key={s} label={s[0]} pct={d?.achievement ?? 0} color={{ CUTTING: accents.teal, SEWING: accents.blue, QUALITY: accents.green }[s]} />
          ))}
        </View>
        {head?.d?.dhu !== null && head?.d?.dhu !== undefined ? <Chips items={[{ text: `DHU ${Number(head.d.dhu).toFixed(1)}%`, tone: head.d.dhu > 5 ? "warning" : "success" }]} /> : null}
      </GlanceCard>,
    );
  }
  if (assets.data) {
    const a = assets.data;
    const avail = mgmt.data?.kpis?.availability_percent;
    cards.push(
      <GlanceCard key="mach" image="machines" title={hm("g_machines")} accent={accents.blue} onPress={() => router.navigate("/machines")}>
        <Big value={n0(a.running)} unit={hm("of_running", { n: n0(a.total) })} />
        {avail !== null && avail !== undefined ? <Note>{hm("availability", { p: avail })}</Note> : null}
        <Chips items={[a.down ? { text: hm("n_down", { n: n0(a.down) }), tone: "danger" } : null, breakdowns.data?.open ? { text: hm("n_open_bd", { n: n0(breakdowns.data.open) }), tone: "warning" } : null]} />
      </GlanceCard>,
    );
  }
  if (orders.data) {
    const o = orders.data;
    cards.push(
      <GlanceCard key="ord" image="order" title={hm("g_orders")} accent={accents.orange} onPress={() => router.push({ pathname: "/order" })}>
        <Big value={n0(o.totals?.orders)} unit={hm("orders_word")} />
        <Note>{hm("fob_styles", { fob: money(o.totals?.value), styles: n0(o.totals?.styles) })}</Note>
        <Chips items={[o.days_left?.overdue ? { text: hm("n_overdue", { n: n0(o.days_left.overdue) }), tone: "dangerSolid" } : null, o.days_left?.week ? { text: hm("n_week", { n: n0(o.days_left.week) }), tone: "warning" } : null]} />
      </GlanceCard>,
    );
  }
  if (budget.data?.counts) {
    const c = budget.data.counts;
    cards.push(
      <GlanceCard key="bud" image="budget" title={hm("g_budget")} accent={accents.green} onPress={() => router.push({ pathname: "/budgets" })}>
        <Big value={n0(c.MINE ?? 0)} unit={hm("waiting_you")} />
        <Note>{hm("budget_counts", { pending: n0(c.PENDING ?? 0), approved: n0(c.APPROVED ?? 0) })}</Note>
        {c.MINE ? <Chips items={[{ text: `${hm("approve")} ›`, tone: "purple" }]} /> : null}
      </GlanceCard>,
    );
  }

  const review = [revC, revS, revQ].reduce((n, l) => n + (l.data?.open ? (l.data.open.refused ?? 0) + (l.data.open.kept ?? 0) : 0), 0);
  const firstManaged = managed[0];
  const attention = [
    challan.data ? { key: "challan", icon: Truck, tone: "#B45309", bg: "#FEF3C7", label: hm("att_challan"), n: challan.data.ready?.length ?? 0, go: () => router.push({ pathname: "/manage/challan", params: { section: "CUTTING" } }) } : null,
    breakdowns.data ? { key: "unack", icon: BellRing, tone: "#B91C1C", bg: "#FEE2E2", label: hm("att_unack"), n: breakdowns.data.unacknowledged ?? 0, go: () => router.push({ pathname: "/breakdowns" }) } : null,
    maint.data ? { key: "pm", icon: Wrench, tone: "#C2410C", bg: "#FFEDD5", label: hm("att_pm"), n: maint.data.overdue ?? 0, go: () => router.push({ pathname: "/work-orders" }) } : null,
    firstManaged ? { key: "review", icon: ClipboardList, tone: "#4338CA", bg: "#E0E7FF", label: hm("att_review"), n: review, go: () => router.push({ pathname: "/manage/review", params: { section: firstManaged } }) } : null,
    phones.data ? { key: "phones", icon: Smartphone, tone: "#1D4ED8", bg: "#DBEAFE", label: hm("att_phones"), n: (Array.isArray(phones.data) ? phones.data : []).filter((p) => p.status === "PENDING").length, go: null } : null,
  ].filter(Boolean);
  const waiting = attention.filter((a) => a.n > 0);

  if (!cards.length && !attention.length) return null;

  return (
    <>
      {cards.length ? (
        <>
          <HomeSection title={hm("glance")} action={parts.length ? hm("all_modules") : undefined} onAction={() => router.navigate("/production")} />
          <View style={{ flexDirection: "row", flexWrap: "wrap", gap: space[3] }}>{cards}</View>
        </>
      ) : null}
      {attention.length ? (
        <>
          <HomeSection title={hm("attention")} />
          <AttentionList items={waiting} />
        </>
      ) : null}
    </>
  );
}

function GlanceCard({ image, title, accent, onPress, children }) {
  const colors = useColors();

  return (
    <Pressable
      accessibilityRole="button"
      onPress={onPress}
      style={({ pressed }) => [{ flexBasis: "47%", flexGrow: 1, minHeight: 150, padding: space[3], paddingLeft: space[3] + 4, borderRadius: 18, borderWidth: 1, borderColor: colors.border, backgroundColor: pressed ? colors.surfaceMuted : colors.surface, overflow: "hidden" }, shadow(colors)]}
    >
      <View style={{ position: "absolute", left: 0, top: 0, bottom: 0, width: 4, backgroundColor: accent }} />
      <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
        <TileIcon image={image} size={28} lift={false} />
        <Text style={{ fontFamily: fonts.bold, fontSize: 13, color: colors.heading ?? colors.foreground }} numberOfLines={1}>
          {title}
        </Text>
      </View>
      {children}
    </Pressable>
  );
}

function Big({ value, unit }) {
  const colors = useColors();

  return (
    <Text style={{ marginTop: 8, fontFamily: fonts.bold, fontSize: 24, lineHeight: 30, color: colors.heading ?? colors.foreground }} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7}>
      {value}
      {unit ? <Text style={{ fontFamily: fonts.semibold, fontSize: 12, color: colors.foregroundMuted }}>{` ${unit}`}</Text> : null}
    </Text>
  );
}

function Note({ children }) {
  return (
    <Text tone="foregroundMuted" style={{ fontSize: 11, lineHeight: 15, marginTop: 2 }} numberOfLines={2}>
      {children}
    </Text>
  );
}

function MiniBar({ label, pct, color }) {
  const colors = useColors();
  const w = Math.max(0, Math.min(100, Number(pct ?? 0)));

  return (
    <View style={{ flexDirection: "row", alignItems: "center", gap: 6 }}>
      <Text style={{ width: 12, fontSize: 10, fontFamily: fonts.bold, color: colors.foregroundMuted }}>{label}</Text>
      <View style={{ flex: 1, height: 6, borderRadius: 3, backgroundColor: colors.surfaceMuted, overflow: "hidden" }}>
        <View style={{ width: `${w}%`, height: 6, borderRadius: 3, backgroundColor: color }} />
      </View>
      <Text style={{ width: 32, textAlign: "right", fontSize: 10, fontFamily: fonts.bold, color: colors.foregroundMuted }}>{`${Math.round(w)}%`}</Text>
    </View>
  );
}

const CHIP = {
  danger: ["#FEE2E2", "#B91C1C"],
  dangerSolid: ["#DC2626", "#ffffff"],
  warning: ["#FEF3C7", "#B45309"],
  success: ["#DCFCE7", "#15803D"],
  purple: ["#EDE9FE", "#6D28D9"],
};

function Chips({ items }) {
  const shown = items.filter(Boolean);
  if (!shown.length) return null;

  return (
    <View style={{ flexDirection: "row", flexWrap: "wrap", gap: 6, marginTop: 8 }}>
      {shown.map((c) => (
        <View key={c.text} style={{ paddingHorizontal: 8, paddingVertical: 3, borderRadius: 99, backgroundColor: CHIP[c.tone]?.[0] ?? "#F1F5F9" }}>
          <Text style={{ fontSize: 10.5, fontFamily: fonts.bold, color: CHIP[c.tone]?.[1] ?? "#334155" }}>{c.text}</Text>
        </View>
      ))}
    </View>
  );
}

function AttentionList({ items }) {
  const colors = useColors();

  return (
    <View style={[{ borderRadius: 18, borderWidth: 1, borderColor: colors.border, backgroundColor: colors.surface, paddingHorizontal: space[3] }, shadow(colors)]}>
      {items.length === 0 ? (
        <Text tone="foregroundMuted" style={{ paddingVertical: space[4], textAlign: "center" }}>
          {hm("all_clear")}
        </Text>
      ) : null}
      {items.map((a, i) => (
        <Pressable
          key={a.key}
          accessibilityRole="button"
          disabled={!a.go}
          onPress={a.go ?? undefined}
          style={({ pressed }) => ({ flexDirection: "row", alignItems: "center", gap: space[3], paddingVertical: space[3], borderTopWidth: i ? 1 : 0, borderTopColor: colors.border, opacity: pressed ? 0.7 : 1 })}
        >
          <View style={{ width: 34, height: 34, borderRadius: 10, backgroundColor: a.bg, alignItems: "center", justifyContent: "center" }}>
            <a.icon size={17} color={a.tone} />
          </View>
          <Text style={{ flex: 1, fontFamily: fonts.semibold, fontSize: 13.5 }} numberOfLines={2}>
            {a.label}
          </Text>
          <View style={{ minWidth: 30, paddingHorizontal: 8, paddingVertical: 2, borderRadius: 99, backgroundColor: a.bg, alignItems: "center" }}>
            <Text style={{ fontFamily: fonts.bold, fontSize: 12, color: a.tone }}>{n0(a.n)}</Text>
          </View>
        </Pressable>
      ))}
    </View>
  );
}
