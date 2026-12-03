/**
 * A driver's Account (Transport step 4; user, 2026-12-02): his photo and his
 * driving licence's — taken here with the camera, and seen by Transport on
 * the web — his name, ID, type, vendor, phone, vehicle, licence number, class
 * and expiry; My Pay, the language, his PIN, and signing out.
 */
import { useState } from "react";
import { Image, Pressable, View } from "react-native";
import { router } from "expo-router";
import Constants from "expo-constants";
import { Banknote, Camera, Globe, IdCard, KeyRound, LogOut } from "lucide-react-native";
import { File } from "expo-file-system";
import { Alert, Button, DetailRow, Screen, Text } from "../../components/ui";
import { PageHero, SectionCard } from "../../components/hero";
import { PhotoCapture } from "../../components/machinery";
import { DriverPhoto, m } from "../../components/driver-ui";
import { LOCALES, applyLocale, currentLocale } from "../../lib/i18n";
import { useSession } from "../../lib/session";
import { fonts, space } from "../../theme/tokens";
import { useColors } from "../../theme/theme";

const day = (d) => (d ? `${d.slice(8, 10)}/${d.slice(5, 7)}/${d.slice(0, 4)}` : "—");

export default function DriverAccount() {
  const colors = useColors();
  const { session, call, refresh, signOut } = useSession();
  const [camera, setCamera] = useState(null); // "photo" | "licence"
  const [busy, setBusy] = useState(null);
  const [error, setError] = useState(null);
  const [local, setLocal] = useState({});
  const driver = session?.profile?.driver;
  const company = session?.profile?.company;

  if (session?.kind !== "DRIVER") return null;

  // Taken: shown at once from the phone, sent, then his profile asked again.
  const upload = async (field, shot) => {
    setCamera(null);
    setLocal((l) => ({ ...l, [field]: shot.uri }));
    setBusy(field);
    setError(null);
    try {
      const form = new FormData();
      form.append("file", new File(shot.uri));
      const photo = await call("/transport/mobile/photos", { method: "POST", body: form, deadline: 60000 });
      await call("/transport/mobile/profile", { method: "POST", body: { [field === "photo" ? "photo_id" : "licence_photo_id"]: photo.id } });
      await refresh();
    } catch (caught) {
      setError(caught.status === 0 ? m("photo_offline") : caught.message);
    } finally {
      setBusy(null);
    }
  };
  const other = LOCALES.find((l) => l.value !== currentLocale()) ?? LOCALES[0];

  return (
    <Screen bleed tab header={<PageHero title={m("tab.account")} />}>
      <View style={{ gap: space[4] }}>
        {error ? <Alert>{error}</Alert> : null}

        {/* His photo: press to take a new one. */}
        <View style={{ alignItems: "center", gap: space[2] }}>
          <Pressable accessibilityRole="button" accessibilityLabel={m("photo_change")} onPress={() => setCamera("photo")}>
            {local.photo ? <Image source={{ uri: local.photo }} style={{ width: 110, height: 110, borderRadius: 55 }} /> : <DriverPhoto id={driver?.photo_id} size={110} />}
            <View style={{ position: "absolute", right: 0, bottom: 0, width: 36, height: 36, borderRadius: 18, alignItems: "center", justifyContent: "center", backgroundColor: colors.brand, borderWidth: 2, borderColor: colors.surface }}>
              <Camera size={18} color="#ffffff" />
            </View>
          </Pressable>
          <Text style={{ fontFamily: fonts.bold, fontSize: 20 }}>{driver?.name}</Text>
          <Text tone="foregroundMuted">
            {driver?.code} · {driver?.type === "RENTAL" ? m("rental") : m("company")}
          </Text>
          {busy === "photo" ? (
            <Text variant="small" tone="foregroundMuted">
              {m("photo_sending")}
            </Text>
          ) : null}
        </View>

        <SectionCard title={m("about_me")}>
          <DetailRow label={m("company_name")} value={company?.name ?? "—"} />
          {driver?.vendor ? <DetailRow label={m("vendor")} value={driver.vendor} /> : null}
          <DetailRow label={m("phone")} value={driver?.phone ?? "—"} />
          <DetailRow label={m("vehicle")} value={driver?.vehicle ?? "—"} />
        </SectionCard>

        {/* His licence: number, class, expiry and its photo. */}
        <SectionCard icon={IdCard} title={m("licence")}>
          <DetailRow label={m("licence_no")} value={driver?.licence_no ?? "—"} />
          <DetailRow label={m("licence_class")} value={driver?.licence_class ? m(`class.${driver.licence_class}`) : "—"} />
          <DetailRow label={m("licence_expiry")} value={day(driver?.licence_expiry)} />
          <Pressable accessibilityRole="button" onPress={() => setCamera("licence")} style={{ borderRadius: 12, overflow: "hidden", borderWidth: 1, borderStyle: "dashed", borderColor: colors.border, alignItems: "center", justifyContent: "center", minHeight: 150 }}>
            {local.licence ? (
              <Image source={{ uri: local.licence }} style={{ width: "100%", height: 190 }} resizeMode="cover" />
            ) : driver?.licence_photo_id ? (
              <DriverPhoto id={driver.licence_photo_id} size={190} round={false} style={{ width: "100%", height: 190 }} />
            ) : (
              <View style={{ alignItems: "center", gap: space[2], padding: space[4] }}>
                <Camera size={28} color={colors.foregroundMuted} />
                <Text tone="foregroundMuted">{m("licence_photo_take")}</Text>
              </View>
            )}
          </Pressable>
          <Text variant="small" tone="foregroundMuted">
            {busy === "licence" ? m("photo_sending") : m("licence_photo_hint")}
          </Text>
        </SectionCard>

        <View style={{ gap: space[3] }}>
          <Button variant="outline" icon={Banknote} onPress={() => router.push("/driver/pay")}>
            {m("my_pay")}
          </Button>
          <Button variant="outline" icon={Globe} onPress={() => applyLocale(other.value)}>
            {other.label}
          </Button>
          <Button variant="outline" icon={KeyRound} onPress={() => router.push("/change-pin")}>
            {m("change_pin")}
          </Button>
          <Button variant="outline" icon={LogOut} onPress={() => signOut()}>
            {m("sign_out")}
          </Button>
        </View>
        <Text variant="helper" tone="foregroundSubtle" style={{ textAlign: "center" }}>
          {m("version", { v: Constants.expoConfig?.version ?? "" })}
        </Text>
      </View>
      <PhotoCapture open={camera !== null} onClose={() => setCamera(null)} onPhoto={(shot) => upload(camera, shot)} />
    </Screen>
  );
}
