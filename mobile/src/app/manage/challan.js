/**
 * Cutting Challan on the cutting manager's phone (user, 2026-11-28: "কাটিং
 * ওয়ায়েজ কোয়ান্টিটি ফুল ফিল এন্টি করে চালান করতে হবে, তারপর সুইং শুরু করতে
 * পারবে"; and the whole flow on the app alone). As on the web: the jobs ready
 * to send (every part passed, the order bundled in full) are sent to sewing on
 * a challan; the jobs still at cutting say why not yet; the challans made can
 * be taken back until sewing starts. Printing stays on the web.
 */
import { useState } from "react";
import { Alert as Ask, View } from "react-native";
import { router } from "expo-router";
import { Ban, Send, Truck } from "lucide-react-native";
import { Alert, Badge, Button, Card, Header, Input, Screen, Text } from "../../components/ui";
import { Sheet, Toast, num } from "../../components/tally";
import { Figures, LoadState, dayLabel, q, todayDhaka, useLoad } from "../../components/manage";
import { t } from "../../lib/i18n";
import { useSession } from "../../lib/session";
import { space } from "../../theme/tokens";
import { PageHero } from "../../components/hero";

const c = (key, params) => q(`challan.${key}`, params);

export default function Challan() {
  const { call } = useSession();
  const list = useLoad("/quality-tally/cut-challans");
  const [making, setMaking] = useState(null);
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState(null);
  const data = list.data;

  const make = async () => {
    setBusy(true);
    try {
      const res = await call("/quality-tally/cut-challans", { method: "POST", body: { job_id: making.job_id, challan_date: todayDhaka(), remarks: making.remarks || null } });
      setMaking(null);
      setNotice({ tone: "success", text: c("made_toast", { no: res.challan_no }) });
      list.reload();
    } catch (e) {
      setNotice({ tone: "danger", text: e.errors ? Object.values(e.errors)[0]?.[0] : e.message });
    } finally {
      setBusy(false);
    }
  };

  const cancel = (row) =>
    Ask.alert(c("cancel_title", { no: row.challan_no }), c("cancel_body"), [
      { text: t("mobile", "close"), style: "cancel" },
      {
        text: c("cancel"),
        style: "destructive",
        onPress: async () => {
          try {
            await call(`/quality-tally/cut-challans/${row.id}`, { method: "DELETE" });
            setNotice({ tone: "success", text: c("cancelled_toast") });
            list.reload();
          } catch (e) {
            setNotice({ tone: "danger", text: e.errors ? Object.values(e.errors)[0]?.[0] : e.message });
          }
        },
      },
    ]);

  const job = (r) => (
    <View style={{ gap: 2 }}>
      <Text variant="cardTitle" numberOfLines={1}>
        {r.job_no} · {r.style}
      </Text>
      <Text variant="small" tone="foregroundMuted" numberOfLines={1}>
        {[r.buyer, r.color, r.po_no ? `PO ${r.po_no}` : null].filter(Boolean).join(" · ")}
      </Text>
    </View>
  );

  return (
    <View style={{ flex: 1 }}>
      <Screen bleed header={<PageHero title={q("screens.cutting-challan")} onBack={() => router.back()} backLabel={t("mobile", "back")} />}>
        <LoadState {...list} />

        {/* Ready to send. */}
        <Text variant="sectionTitle">{c("ready")}</Text>
        <Text variant="small" tone="foregroundMuted">
          {c("ready_hint")}
        </Text>
        {data && !data.ready.length ? <Text tone="foregroundMuted">{c("empty_ready")}</Text> : null}
        {(data?.ready ?? []).map((r) => (
          <Card key={r.job_id} style={{ padding: space[4], gap: space[2], borderLeftWidth: 4, borderLeftColor: "#16A34A" }}>
            {job(r)}
            <Figures items={[[c("order_qty"), num(r.order_qty)], [c("bundled"), num(r.bundled), "success"], [c("bundles"), num(r.bundles)]]} />
            <Button icon={Send} onPress={() => setMaking({ ...r, remarks: "" })} style={{ minHeight: 44 }}>
              {c("make")}
            </Button>
          </Card>
        ))}

        {/* Still at cutting, and why. */}
        <Text variant="sectionTitle" style={{ marginTop: space[2] }}>
          {c("waiting")}
        </Text>
        {data && !data.waiting.length ? <Text tone="foregroundMuted">{c("empty_waiting")}</Text> : null}
        {(data?.waiting ?? []).map((r) => (
          <Card key={r.job_id} style={{ padding: space[4], gap: space[2] }}>
            {job(r)}
            <Figures items={[[c("bundles_done"), `${num(r.bundles_done)}/${num(r.bundles)}`], [c("bundled"), `${num(r.bundled)}/${num(r.order_qty)}`, r.bundled >= r.order_qty ? "success" : "warning"]]} />
            <View style={{ flexDirection: "row", gap: space[2], padding: space[2], borderRadius: 10, backgroundColor: "#FFF7E6" }}>
              <Truck size={16} color="#B45309" />
              <Text variant="small" style={{ flex: 1, color: "#92400E" }}>
                {r.why}
              </Text>
            </View>
          </Card>
        ))}

        {/* The challans made. */}
        <Text variant="sectionTitle" style={{ marginTop: space[2] }}>
          {c("made")}
        </Text>
        {data && !data.challans.length ? <Text tone="foregroundMuted">{c("empty_made")}</Text> : null}
        {(data?.challans ?? []).map((r) => (
          <Card key={r.id} style={{ padding: space[4], gap: space[2] }}>
            <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
              <Text variant="cardTitle" style={{ flex: 1 }}>
                {r.challan_no}
              </Text>
              <Badge tone="brand">{dayLabel(r.challan_date)}</Badge>
            </View>
            {job(r)}
            <Figures items={[[c("qty"), num(r.qty)], [c("bundles"), num(r.bundles)], [c("line"), r.line ?? c("any_line")]]} />
            {r.by ? (
              <Text variant="small" tone="foregroundMuted">
                {c("by")}: {r.by}
              </Text>
            ) : null}
            {r.cancellable ? (
              <Button variant="outline" icon={Ban} onPress={() => cancel(r)} style={{ minHeight: 40 }}>
                {c("cancel")}
              </Button>
            ) : null}
          </Card>
        ))}
      </Screen>

      <Sheet
        open={making !== null}
        onClose={() => setMaking(null)}
        title={making ? c("make_title", { job: making.job_no }) : ""}
        icon={Send}
        footer={
          <Button icon={Send} loading={busy} onPress={make} style={{ flex: 1 }}>
            {c("make")}
          </Button>
        }
      >
        {making ? (
          <View style={{ gap: space[3] }}>
            <Alert tone="info">{c("make_hint", { qty: num(making.bundled), bundles: num(making.bundles) })}</Alert>
            <Input label={c("remarks")} value={making.remarks} onChangeText={(v) => setMaking({ ...making, remarks: v })} maxLength={255} />
          </View>
        ) : null}
      </Sheet>
      <Toast notice={notice} onClose={() => setNotice(null)} />
    </View>
  );
}
