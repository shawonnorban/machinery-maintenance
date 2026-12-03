/**
 * The drivers' app's bottom bar (user, 2026-12-02): Dashboard, Trips,
 * Messages (Chat, as every user has it) and Account — the same for a company
 * driver and a rental one. My Pay opens from Dashboard and Account. Tabs are
 * drawn when first opened, so the app starts on the Dashboard alone.
 */
import { Redirect, Tabs } from "expo-router";
import { Text as RNText, View } from "react-native";
import { useSafeAreaInsets } from "react-native-safe-area-context";
import { CircleUserRound, LayoutDashboard, MessageCircle, Route } from "lucide-react-native";
import { faceStyle } from "../../components/ui";
import { t } from "../../lib/i18n";
import { useServer } from "../../lib/server";
import { useSession } from "../../lib/session";
import { fonts } from "../../theme/tokens";
import { shadow, useColors } from "../../theme/theme";

const tab = (key) => t("mobile", `drv.tab.${key}`);
const icon = (Icon) =>
  function TabIcon({ color, focused }) {
    return <Icon size={22} color={color} strokeWidth={focused ? 2.3 : 2} />;
  };

export default function DriverTabs() {
  const server = useServer();
  const { session } = useSession();
  const insets = useSafeAreaInsets();
  const colors = useColors();

  if (!server || !session) return <Redirect href="/sign-in" />;
  if (session.kind !== "DRIVER") return <Redirect href="/" />;

  return (
    <Tabs
      screenOptions={{
        headerShown: false,
        lazy: true,
        tabBarActiveTintColor: colors.brand,
        tabBarActiveBackgroundColor: colors.brandSubtle,
        tabBarItemStyle: { marginHorizontal: 4, marginTop: 4, marginBottom: 4, borderRadius: 18, overflow: "hidden" },
        tabBarInactiveTintColor: colors.foregroundSubtle,
        tabBarStyle: { backgroundColor: colors.surface, borderTopWidth: 1, borderTopColor: colors.border, height: 64 + insets.bottom, paddingTop: 2, paddingBottom: insets.bottom, paddingHorizontal: 4, ...shadow(colors) },
        tabBarLabel: ({ children, color, focused }) => (
          <View style={{ alignItems: "center" }}>
            <RNText numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.8} style={{ color, ...faceStyle(fonts.medium), fontSize: 11, marginBottom: 3, paddingHorizontal: 2 }}>
              {children}
            </RNText>
            <View style={{ width: 36, height: 3, borderRadius: 2, backgroundColor: focused ? colors.brand : "transparent" }} />
          </View>
        ),
        sceneStyle: { backgroundColor: colors.background },
      }}
    >
      <Tabs.Screen name="index" options={{ title: tab("dashboard"), tabBarIcon: icon(LayoutDashboard) }} />
      <Tabs.Screen name="trips" options={{ title: tab("trips"), tabBarIcon: icon(Route) }} />
      <Tabs.Screen name="messages" options={{ title: tab("messages"), tabBarIcon: icon(MessageCircle) }} />
      <Tabs.Screen name="account" options={{ title: tab("account"), tabBarIcon: icon(CircleUserRound) }} />
      <Tabs.Screen name="pay" options={{ href: null }} />
    </Tabs>
  );
}
