/**
 * Order Summary on the phone as a list (user, 2026-12-03), laid out as the
 * Budget List: a search over every field, then the status (All, Ship Out,
 * Shipment Pending, each with its count) and the period (by PO Wise RFI/SD:
 * this month, next month …) as two dropdowns side by side, then one card per order: its artwork,
 * Style Number / Name with its shipment status, Buyer • Dept., Item • Job No,
 * the RFI/SD date and days left, and its figures — Quantity (PCS), FOB, FOB
 * Value. A tap opens the order (its details and its own updates). Only the
 * orders the person sees on the web's sheet (the API decides).
 */
import { memo, useCallback, useEffect, useMemo, useRef, useState } from "react";
import { ActivityIndicator, Image, Pressable, TextInput, View } from "react-native";
import { router } from "expo-router";
import { CalendarDays, CheckCircle2, ChevronRight, Clock, LayoutGrid, Package, Search, Shirt, X } from "lucide-react-native";
import { Alert, Button, Dropdown, Text, useRefresh } from "./ui";
import { StatusPill } from "./hero";
import { serverNow } from "../lib/clock";
import { apiUrl, currentServer } from "../lib/server";
import { useSession } from "../lib/session";
import { t } from "../lib/i18n";
import { fonts, space } from "../theme/tokens";
import { useColors } from "../theme/theme";

const ot = (key, params) => t("mobile", `ord.${key}`, params);
export const list = (v) => (Array.isArray(v) ? v.filter(Boolean).join(", ") : v ?? "");
export const num = (v, digits = 0) => (v === null || v === undefined || v === "" ? "—" : Number(v).toLocaleString("en-US", { minimumFractionDigits: digits, maximumFractionDigits: Math.max(digits, 4) }));
/** Quantity (PCS) as the sheet keeps it, else the colours' pieces added up. */
export const pieces = (v) => v.quantity_pcs ?? (Array.isArray(v.colors) && v.colors.length ? v.colors.reduce((n, c) => n + Number(c?.value || 0), 0) : null);
export const shipped = (v) => String(v.shipment_status ?? "").toLowerCase() === "ship out";
const MON = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
export const day = (v) => (typeof v === "string" && /^\d{4}-\d{2}-\d{2}/.test(v) ? `${v.slice(8, 10)}-${MON[Number(v.slice(5, 7)) - 1]}-${v.slice(2, 4)}` : "—");
const subtle = (colors) => ({ shadowColor: colors.shadow, shadowOffset: { width: 0, height: 1 }, shadowRadius: 3, shadowOpacity: 0.05, elevation: 1 });

/** The periods, by PO Wise RFI/SD, as [from, to] in Dhaka days (null: every order). */
const PERIODS = ["all", "this_month", "next_month", "last_month", "next_3_months", "this_year"];
function rangeOf(period) {
  const now = new Date(serverNow().getTime() + 6 * 3600000);
  const y = now.getUTCFullYear();
  const m = now.getUTCMonth();
  const iso = (d) => d.toISOString().slice(0, 10);
  const month = (offset, span = 1) => [iso(new Date(Date.UTC(y, m + offset, 1))), iso(new Date(Date.UTC(y, m + offset + span, 0)))];

  return { this_month: month(0), next_month: month(1), last_month: month(-1), next_3_months: month(0, 3), this_year: [`${y}-01-01`, `${y}-12-31`] }[period] ?? null;
}

/* ── A card ─────────────────────────────────────────────────────────── */

/**
 * An order's artwork for the phone: the small copy the list carries, else the
 * server's small copy fetched with the session (/files/{id}/view?size=thumb:
 * the bytes at once — the old /download redirected to a signed address the
 * phone could not always reach, and the cards showed only the box icon).
 * `full`: the picture itself, for the large view.
 */
export function artworkSource(row, bearer, full = false) {
  if (!full && row?.artwork_thumb) return { uri: row.artwork_thumb };
  const id = row?.values?.artwork;
  const server = currentServer();
  if (!id || !server) return null;

  return { uri: `${apiUrl(server)}/files/${id}/view${full ? "" : "?size=thumb"}`, headers: { Authorization: `Bearer ${bearer()}` } };
}

const OrderCard = memo(function OrderCard({ row }) {
  const colors = useColors();
  const { bearer } = useSession();
  const v = row.values ?? {};
  const [broken, setBroken] = useState(false);
  const art = broken ? null : artworkSource(row, bearer);
  const out = shipped(v);
  const figure = (label, value, color, first) => (
    <View style={{ flex: 1, alignItems: "center", gap: 2, borderLeftWidth: first ? 0 : 1, borderLeftColor: colors.line }}>
      <Text style={{ fontSize: 11, color: colors.secondary }} numberOfLines={1}>
        {label}
      </Text>
      <Text style={{ fontFamily: fonts.bold, fontSize: 15, color: color ?? colors.heading }} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7}>
        {value}
      </Text>
    </View>
  );
  const left = v.days_left_in_hand;

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={`${list(v.style_number_name)}, ${v.buyer ?? ""}`}
      onPress={() => router.push({ pathname: "/os-order/[id]", params: { id: row.id } })}
      style={({ pressed }) => [{ borderRadius: 16, borderWidth: 1, borderColor: colors.line, backgroundColor: pressed ? colors.tableHead : colors.surface, paddingHorizontal: 14, paddingTop: 14, paddingBottom: 12, gap: 12 }, subtle(colors)]}
    >
      <View style={{ flexDirection: "row", gap: space[3] }}>
        {art ? (
          <Image source={art} onError={() => setBroken(true)} resizeMethod="resize" style={{ width: 56, height: 56, borderRadius: 12, backgroundColor: colors.surfaceMuted }} resizeMode="cover" />
        ) : (
          <View style={{ width: 56, height: 56, borderRadius: 28, backgroundColor: colors.brandSubtle, alignItems: "center", justifyContent: "center" }}>
            <Package size={24} color={colors.primary} strokeWidth={2.2} />
          </View>
        )}
        <View style={{ flex: 1, minWidth: 0, gap: 3 }}>
          <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
            <Text style={{ flex: 1, fontFamily: fonts.bold, fontSize: 16, lineHeight: 21, color: colors.heading }} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.85}>
              {list(v.style_number_name) || "—"}
            </Text>
            <StatusPill tone={out ? "success" : "warning"} size="sm" icon={out ? CheckCircle2 : Clock} label={out ? ot("st_out") : ot("st_pending")} />
          </View>
          <Text style={{ fontFamily: fonts.medium, fontSize: 13, color: colors.body }} numberOfLines={1}>
            {[v.buyer, v.department].filter(Boolean).join("  •  ") || "—"}
          </Text>
          <View style={{ flexDirection: "row", alignItems: "center", gap: 6 }}>
            <Shirt size={14} color={colors.primary} />
            <Text style={{ fontSize: 12, color: colors.body, flexShrink: 1 }} numberOfLines={1}>
              {[v.item, list(v.job_no)].filter(Boolean).join("  •  ") || "—"}
            </Text>
          </View>
          <View style={{ flexDirection: "row", alignItems: "center", gap: 6 }}>
            <CalendarDays size={14} color={colors.secondary} />
            <Text style={{ fontSize: 12, color: colors.secondary }} numberOfLines={1}>
              {`${ot("f.po_wise_rfi_sd")}: ${day(v.po_wise_rfi_sd)}`}
              {left !== undefined && left !== null && !out ? `  •  ${ot("days_n", { n: num(left) })}` : ""}
            </Text>
          </View>
        </View>
        <ChevronRight size={19} color={colors.secondary} style={{ alignSelf: "center" }} />
      </View>
      <View style={{ flexDirection: "row", borderTopWidth: 1, borderTopColor: colors.line, paddingTop: 10 }}>
        {figure(ot("f.quantity_pcs"), num(pieces(v)), null, true)}
        {figure(ot("f.fob"), v.fob !== undefined && v.fob !== null ? `$ ${num(v.fob, 2)}` : "—")}
        {figure(ot("f.fob_value"), v.fob_value !== undefined && v.fob_value !== null ? `$ ${num(v.fob_value, 2)}` : "—", colors.primary)}
      </View>
    </Pressable>
  );
});

/** "Ship Out (1,478)" — a status with its count once the list has come. */
const countLabel = (label, n) => (n === undefined || n === null ? label : `${label} (${Number(n).toLocaleString("en-US")})`);

/* ── The list ───────────────────────────────────────────────────────── */

export function OrderList() {
  const colors = useColors();
  const { call } = useSession();
  const [typed, setTyped] = useState("");
  const [find, setFind] = useState("");
  // Shipment Pending first (user, 2026-12-04): what is still to ship is what is looked for.
  const [status, setStatus] = useState("pending");
  const [period, setPeriod] = useState("all");
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);
  const [loading, setLoading] = useState(false);
  const asked = useRef(0);
  const range = useMemo(() => rangeOf(period), [period]);

  const read = useCallback(
    async (page, keep) => {
      const turn = ++asked.current;
      // Ten at a time, See More for the next ten (user, 2026-12-04): the first page comes quickly.
      const q = new URLSearchParams({ page: String(page), per_page: "10", ship_counts: "1", lite: "1" });
      if (find) q.set("q", find);
      if (status) q.set("ship", status);
      if (range) {
        q.set("r[po_wise_rfi_sd][from]", range[0]);
        q.set("r[po_wise_rfi_sd][to]", range[1]);
      }
      setLoading(true);
      try {
        const answer = await call(`/order-summary/orders?${q}`);
        if (turn !== asked.current) return;
        setData({ rows: [...(keep ?? []), ...answer.rows], page: answer.page, ship: answer.ship });
        setError(null);
      } catch (caught) {
        if (turn === asked.current) setError(caught.message);
      } finally {
        if (turn === asked.current) setLoading(false);
      }
    },
    [call, find, status, range],
  );

  useEffect(() => {
    read(1, null);
  }, [read]);
  // The screen pulled down: the first ten again, the search and filters kept.
  useRefresh(() => read(1, null));
  // The search asks 400 ms after the typing stops.
  useEffect(() => {
    const timer = setTimeout(() => setFind(typed.trim()), 400);
    return () => clearTimeout(timer);
  }, [typed]);

  const more = data && data.page.current < data.page.last;

  return (
    <View style={{ gap: space[3] }}>
      <View style={{ flexDirection: "row", alignItems: "center", gap: space[2], height: 46, paddingHorizontal: space[3], borderRadius: 12, backgroundColor: colors.surface, borderWidth: 1, borderColor: colors.line }}>
        <Search size={20} color={colors.secondary} />
        <TextInput
          value={typed}
          onChangeText={setTyped}
          placeholder={ot("find_order")}
          placeholderTextColor={colors.foregroundSubtle}
          autoCorrect={false}
          returnKeyType="search"
          accessibilityLabel={ot("find_order")}
          style={{ flex: 1, color: colors.body, fontFamily: fonts.regular, fontSize: 13, paddingVertical: 0 }}
        />
        {typed ? (
          <Pressable accessibilityRole="button" accessibilityLabel={ot("clear")} onPress={() => setTyped("")} hitSlop={10}>
            <X size={18} color={colors.secondary} />
          </Pressable>
        ) : null}
      </View>
      {/* The status and the period, side by side (user, 2026-12-03). */}
      <View style={{ flexDirection: "row", gap: space[2] }}>
        <Dropdown
          field
          icon={status === "out" ? CheckCircle2 : status === "pending" ? Clock : LayoutGrid}
          label={ot("status_label")}
          value={status}
          onChange={setStatus}
          style={{ flex: 1 }}
          options={[
            { value: "", label: countLabel(ot("st_all"), data?.ship?.all) },
            { value: "out", label: countLabel(ot("st_out"), data?.ship?.out) },
            { value: "pending", label: countLabel(ot("st_pending"), data?.ship?.pending) },
          ]}
        />
        <Dropdown field icon={CalendarDays} label={ot("period_rfi")} value={period} onChange={setPeriod} style={{ flex: 1 }} options={PERIODS.map((p) => ({ value: p, label: ot(`per.${p}`) }))} />
      </View>
      {error ? <Alert>{error}</Alert> : null}
      {data ? (
        <Text style={{ fontSize: 12, color: colors.secondary }}>{ot("orders_count", { n: data.page.total.toLocaleString("en-US") })}</Text>
      ) : null}
      {(data?.rows ?? []).map((row) => (
        <OrderCard key={row.id} row={row} />
      ))}
      {data && data.rows.length === 0 ? (
        <Text tone="foregroundMuted" style={{ textAlign: "center", paddingVertical: space[6] }}>
          {ot("no_orders")}
        </Text>
      ) : null}
      {!data && loading ? <ActivityIndicator color={colors.primary} style={{ marginVertical: space[6] }} /> : null}
      {more ? (
        <Button variant="outline" onPress={() => read(data.page.current + 1, data.rows)} loading={loading}>
          {ot("more_orders")}
        </Button>
      ) : data && data.rows.length ? (
        <Text style={{ textAlign: "center", color: colors.secondary, fontSize: 11, marginVertical: space[2] }}>{ot("end_orders", { n: data.page.total.toLocaleString("en-US") })}</Text>
      ) : null}
    </View>
  );
}
