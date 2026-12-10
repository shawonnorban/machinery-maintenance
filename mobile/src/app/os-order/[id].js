/**
 * One order on the phone (user, 2026-12-03): View — its details in four parts
 * (Order & Style · Order & Shipment · Fabric & Commercial · FFP & Production),
 * the fields the user named, as the web's sheet holds them — and Updates, this
 * order's own change log (every save, cell by cell). Read only.
 */
import { useEffect, useState } from "react";
import { Image, Modal, Pressable, View } from "react-native";
import { router, useLocalSearchParams } from "expo-router";
import { CheckCircle2, Clock, Factory, FileClock, Layers, Package, Ship, X } from "lucide-react-native";
import { Alert, DetailRow, PillTabs, Screen, Text } from "../../components/ui";
import { HeroBell, PageHero, SectionCard, StatusPill } from "../../components/hero";
import { ChangeLog } from "../../components/change-log";
import { artworkSource, list, num, pieces, shipped } from "../../components/order-list";
import { currentServer } from "../../lib/server";
import { t } from "../../lib/i18n";
import { useSession } from "../../lib/session";
import { fonts, space } from "../../theme/tokens";
import { useColors } from "../../theme/theme";

const ot = (key, params) => t("mobile", `ord.${key}`, params);
const MON = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
const day = (v) => (typeof v === "string" && /^\d{4}-\d{2}-\d{2}/.test(v) ? `${v.slice(8, 10)}-${MON[Number(v.slice(5, 7)) - 1]}-${v.slice(2, 4)}` : v ?? "—");

/** How each field is read: the kind of value it holds. */
const DATE = new Set(["tp_rcvd_date", "last_update", "po_wise_rfi_sd", "shipout_date", "actual_po_issue_date", "yarn_booking_date", "rfi_plan_date"]);
const DAYS = new Set(["days_left_in_hand", "actual_leadtime_vs_confirm", "rfi_diff_in_plan"]);
const MONEY = new Set(["fob_value"]);
const PRICE = new Set(["fob"]);

/** The four parts and their fields, in the user's order (2026-12-03). */
const PARTS = [
  // The artwork is at the top left of the order, not a row here (user, 2026-12-03).
  { key: "style", icon: Package, fields: ["sl", "buyer", "department", "order_type", "tp_rcvd_date", "item", "style_number_name", "job_no", "last_update"] },
  { key: "shipment", icon: Ship, fields: ["colors", "quantity_pcs", "po_wise_rfi_sd", "days_left_in_hand", "shipment_mode", "fob", "fob_value", "price_status", "shipout_date", "shipout_condition", "shipment_status"] },
  { key: "fabric", icon: Layers, fields: ["fabric_type", "gsm", "sustainability", "actual_leadtime_vs_confirm", "actual_po_issue_date", "short_order_status", "yarn_booking_date", "yarn_status", "fabric_status", "trims_status"] },
  { key: "production", icon: Factory, fields: ["ffp_status", "prod_file_status", "garment_production_status", "rfi_plan_date", "rfi_diff_in_plan", "reason_of_discount_penalty", "remarks"] },
];

function valueOf(key, v) {
  const raw = key === "quantity_pcs" ? pieces(v) : v[key];
  if (raw === null || raw === undefined || raw === "" || (Array.isArray(raw) && raw.length === 0)) return "—";
  if (DATE.has(key)) return day(raw);
  if (DAYS.has(key)) return ot("days_n", { n: num(raw) });
  if (MONEY.has(key)) return num(raw, 2);
  if (PRICE.has(key)) return num(raw, 2);
  if (key === "quantity_pcs" || key === "sl") return num(raw);
  return list(raw);
}

export default function OrderView() {
  const { id } = useLocalSearchParams();
  const colors = useColors();
  const { call, bearer } = useSession();
  const [row, setRow] = useState(null);
  const [error, setError] = useState(null);
  const [tab, setTab] = useState("view");
  const [big, setBig] = useState(false);
  const [broken, setBroken] = useState(false);

  useEffect(() => {
    let live = true;
    call(`/order-summary/orders/${encodeURIComponent(id)}`)
      .then((r) => live && setRow(r))
      .catch((e) => live && setError(e.message));
    return () => {
      live = false;
    };
  }, [call, id]);
  // The screen pulled down: the order read again.
  const reread = () =>
    call(`/order-summary/orders/${encodeURIComponent(id)}`).then(
      (r) => {
        setRow(r);
        setBroken(false);
        setError(null);
      },
      (e) => setError(e.message),
    );

  const v = row?.values ?? {};
  const title = list(v.style_number_name) || ot("order_one");
  const server = currentServer();
  const full = v.artwork && server ? artworkSource(row, bearer, true) : null;
  // The small copy, else the picture itself (a big JPEG has no small copy on the server).
  const art = row && !broken ? artworkSource(row, bearer) : null;

  return (
    <Screen bleed onRefresh={reread} header={<PageHero title={title} subtitle={v.buyer} icon={Package} onBack={() => (router.canGoBack() ? router.back() : router.replace("/order"))} right={<HeroBell />} />}>
      <PillTabs
        value={tab}
        onChange={setTab}
        options={[
          { value: "view", label: ot("tab_view"), icon: Package },
          { value: "updates", label: ot("tab_updates"), icon: FileClock },
        ]}
      />
      {error ? <Alert>{error}</Alert> : null}
      {tab === "updates" ? (
        <ChangeLog kind="order-summary" order={id} />
      ) : !row ? (
        <Text tone="foregroundMuted" style={{ textAlign: "center", paddingVertical: space[6] }}>
          {t("mobile", "mgr.loading")}
        </Text>
      ) : (
        <View style={{ gap: space[4] }}>
          {/* The order at a glance: its artwork top left (a tap shows it large), then style, buyer, job and shipment status. */}
          <View style={{ flexDirection: "row", gap: space[3], padding: space[3], borderRadius: 16, borderWidth: 1, borderColor: colors.border, backgroundColor: colors.surface }}>
            <Pressable accessibilityRole="imagebutton" accessibilityLabel={ot("f.artwork")} onPress={() => art && setBig(true)}>
              {art ? (
                <Image source={art} onError={() => setBroken(true)} resizeMethod="resize" style={{ width: 112, height: 112, borderRadius: 12, backgroundColor: colors.surfaceMuted }} resizeMode="contain" />
              ) : (
                <View style={{ width: 112, height: 112, borderRadius: 12, alignItems: "center", justifyContent: "center", backgroundColor: colors.brandSubtle }}>
                  <Package size={36} color={colors.brand} />
                </View>
              )}
            </Pressable>
            <View style={{ flex: 1, minWidth: 0, gap: space[1.5], justifyContent: "center" }}>
              <Text style={{ fontFamily: fonts.bold, fontSize: 18 }} numberOfLines={2}>
                {list(v.style_number_name) || "—"}
              </Text>
              <Text tone="foregroundMuted" numberOfLines={1}>
                {[v.buyer, v.department].filter(Boolean).join("  •  ") || "—"}
              </Text>
              {v.job_no ? (
                <Text style={{ fontFamily: fonts.semibold, fontSize: 13 }} numberOfLines={1}>
                  {list(v.job_no)}
                </Text>
              ) : null}
              <View style={{ alignSelf: "flex-start" }}>
                <StatusPill tone={shipped(v) ? "success" : "warning"} size="sm" icon={shipped(v) ? CheckCircle2 : Clock} label={shipped(v) ? ot("st_out") : ot("st_pending")} />
              </View>
            </View>
          </View>
          {PARTS.map((part) => (
            <SectionCard key={part.key} icon={part.icon} title={ot(`part.${part.key}`)}>
              {part.fields.map((key) =>
                key === "colors" && Array.isArray(v.colors) && v.colors.length ? (
                  <View key={key} style={{ gap: space[1] }}>
                    <Text variant="label" tone="foregroundMuted">
                      {ot("f.colors")}
                    </Text>
                    {v.colors.map((c, i) => (
                      <View key={i} style={{ flexDirection: "row", gap: space[2] }}>
                        <Text style={{ flex: 1, fontSize: 13 }}>{c?.label ?? "—"}</Text>
                        <Text style={{ fontFamily: fonts.semibold, fontSize: 13 }}>{num(c?.value)}</Text>
                      </View>
                    ))}
                  </View>
                ) : (
                  <DetailRow key={key} label={ot(`f.${key}`)} value={valueOf(key, v)} />
                ),
              )}
            </SectionCard>
          ))}
        </View>
      )}

      {/* The artwork large; the original, fetched with the session. */}
      <Modal visible={big} transparent animationType="fade" onRequestClose={() => setBig(false)}>
        <Pressable onPress={() => setBig(false)} style={{ flex: 1, backgroundColor: "rgba(0,0,0,0.85)", alignItems: "center", justifyContent: "center", padding: space[4] }}>
          <Image source={full ?? { uri: row?.artwork_thumb }} defaultSource={row?.artwork_thumb ? { uri: row.artwork_thumb } : undefined} style={{ width: "100%", height: "80%" }} resizeMode="contain" />
          <View style={{ position: "absolute", top: 48, right: 20 }}>
            <X size={28} color="#ffffff" />
          </View>
        </Pressable>
      </Modal>
    </Screen>
  );
}
