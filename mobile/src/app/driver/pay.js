/**
 * A driver's own pay (Transport step 4, part 2; plan §11.2 "Mine" — read
 * only): this month so far from his ended trips and days, then each month as
 * Transport worked it out — the night bill (earlier months), holiday pay and
 * OT; whether it is approved, and paid to him (a rental driver, with how) or
 * sent with his salary (a company driver).
 */
import { useCallback, useState } from "react";
import { View } from "react-native";
import { router, useFocusEffect } from "expo-router";
import { Banknote } from "lucide-react-native";
import { Alert, Screen, Text } from "../../components/ui";
import { PageHero, SectionCard, StatusPill } from "../../components/hero";
import { t } from "../../lib/i18n";
import { useSession } from "../../lib/session";
import { fonts, space } from "../../theme/tokens";
import { useColors } from "../../theme/theme";

const m = (key, params) => t("mobile", `drv.${key}`, params);
const money = (n) => Number(n ?? 0).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
const monthName = (ym) => `${MONTHS[Number(ym.slice(5, 7)) - 1]} ${ym.slice(0, 4)}`;

export default function DriverPay() {
  const { session, call } = useSession();
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);

  useFocusEffect(
    useCallback(() => {
      call("/transport/mobile/pay")
        .then((d) => {
          setData(d);
          setError(null);
        })
        .catch((e) => setError(e.status === 0 ? m("no_network") : e.message));
    }, [call]),
  );

  if (session?.kind !== "DRIVER") return null;

  return (
    <Screen bleed header={<PageHero title={m("my_pay")} icon={Banknote} onBack={() => router.back()} />}>
      <View style={{ gap: space[4] }}>
        {error ? <Alert tone="warning">{error}</Alert> : null}
        {data ? (
          <>
            <SectionCard title={m("so_far", { month: monthName(data.so_far.month) })}>
              <Lines row={data.so_far} type={data.driver_type} />
            </SectionCard>
            {data.months.length === 0 ? (
              <Text tone="foregroundMuted" style={{ textAlign: "center" }}>
                {m("no_months")}
              </Text>
            ) : null}
            {data.months.map((row) => (
              <SectionCard key={row.month} title={monthName(row.month)} right={<PayState row={row} type={data.driver_type} />}>
                <Lines row={row} type={data.driver_type} />
              </SectionCard>
            ))}
          </>
        ) : null}
      </View>
    </Screen>
  );
}

/** Trips and days, then each amount, then the total. */
function Lines({ row, type }) {
  const colors = useColors();
  const line = (label, value, bold = false) => (
    <View style={{ flexDirection: "row", justifyContent: "space-between" }}>
      <Text tone={bold ? "foreground" : "foregroundMuted"} style={bold ? { fontFamily: fonts.bold } : null}>
        {label}
      </Text>
      <Text style={{ fontFamily: bold ? fonts.bold : fonts.semibold }}>{value}</Text>
    </View>
  );

  return (
    <View style={{ gap: space[2] }}>
      <Text variant="small" tone="foregroundMuted">
        {type === "RENTAL" ? m("days_n", { n: row.duties }) : m("trips_n", { n: row.trips })}
      </Text>
      {Number(row.night_bill) > 0 ? line(m("night_bill"), money(row.night_bill)) : null}
      {line(m("holiday_bill"), money(row.holiday_bill))}
      {line(m("ot", { hours: row.ot_hours }), money(row.ot_amount))}
      <View style={{ height: 1, backgroundColor: colors.border }} />
      {line(m("total"), money(row.total), true)}
    </View>
  );
}

/** Draft, approved, paid (and how) or sent with the salary. */
function PayState({ row, type }) {
  if (row.status === "PAID") return <StatusPill tone="success" size="sm" label={row.payment_method ? m("paid_by", { how: m(`method.${row.payment_method}`) }) : m("paid")} />;
  if (type === "COMPANY" && row.payroll) return <StatusPill tone="success" size="sm" label={m("with_salary")} />;
  if (row.status === "APPROVED") return <StatusPill tone="info" size="sm" label={m("approved")} />;

  return <StatusPill tone="warning" size="sm" label={m("draft")} />;
}
