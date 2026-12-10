/**
 * Notifications on the phone (user, 2026-12-03: every notification, always
 * with sound). The server sends each bell notification and chat message to
 * Firebase; this file gives the server the phone's token, makes Android's
 * channels (one per kind, so a person may silence one in the phone's
 * settings), and opens the right screen when a notification is pressed.
 *
 * An app built before push (no native module) simply has none: every call
 * here is a no-op there, never an error.
 */
import { Platform } from "react-native";
import Storage from "expo-sqlite/kv-store";
import { requireOptionalNativeModule } from "expo-modules-core";
import { APP_VERSION } from "./api";

// An older build has the JS but not the native half; requiring it then is reported as a crash even
// inside try/catch, so the native module is looked for first (as the chat's optional pickers do).
let N = null;
if (requireOptionalNativeModule("ExpoPushTokenManager") && requireOptionalNativeModule("ExpoNotificationChannelManager")) {
  try {
    N = require("expo-notifications");
  } catch {
    N = null;
  }
}

/** Whether this build can show push notifications. */
export const pushAvailable = () => N !== null;

const SENT = "push.token";

/** Android's channels; the server names one in every message. */
const CHANNELS = [
  ["chat", "Chat"],
  ["trips", "Trips"],
  ["approvals", "Approvals"],
  ["general", "Notifications"],
];

let ready = null;

/** Once per start: how a notification shows while the app is open, and the channels. */
export function setupPush() {
  if (!N || ready) return ready;
  try {
    N.setNotificationHandler({
      handleNotification: async () => ({ shouldShowBanner: true, shouldShowList: true, shouldPlaySound: true, shouldSetBadge: false }),
    });
  } catch {
    // An older build without the native half.
    N = null;
    return null;
  }
  ready =
    Platform.OS === "android"
      ? Promise.all(
          CHANNELS.map(([id, name]) =>
            N.setNotificationChannelAsync(id, {
              name,
              importance: N.AndroidImportance.HIGH,
              sound: "default",
              vibrationPattern: [0, 250, 150, 250],
              lightColor: "#2563EB",
              lockscreenVisibility: N.AndroidNotificationVisibility.PUBLIC,
            }),
          ),
        ).catch(() => {})
      : Promise.resolve();

  return ready;
}

/**
 * After sign-in (and at each start): asks once for leave to notify, then
 * hands the phone's token to the server. `call` is the session's request.
 */
export async function registerPush(call) {
  if (!N) return;
  try {
    await setupPush();
    let { status } = await N.getPermissionsAsync();
    if (status !== "granted") ({ status } = await N.requestPermissionsAsync());
    if (status !== "granted") return;
    const { data: token } = await N.getDevicePushTokenAsync();
    if (!token) return;
    await call("/push-devices", { method: "POST", body: { token, platform: Platform.OS === "ios" ? "ios" : "android", app_version: APP_VERSION } });
    Storage.setItemSync(SENT, token);
  } catch {
    // No leave, no network, no Google services: the bell in the app still has it all.
  }
}

/** A token Firebase changed while the app runs: told to the server at once. */
export function watchPushToken(call) {
  if (!N) return () => {};
  const sub = N.addPushTokenListener(({ data: token }) => {
    if (!token || token === Storage.getItemSync(SENT)) return;
    call("/push-devices", { method: "POST", body: { token, platform: Platform.OS === "ios" ? "ios" : "android", app_version: APP_VERSION } })
      .then(() => Storage.setItemSync(SENT, token))
      .catch(() => {});
  });

  return () => sub.remove();
}

/** On sign-out, before the token goes: this phone stops getting the person's notifications. */
export async function unregisterPush(request, bearer) {
  const token = Storage.getItemSync(SENT);
  if (!token || !bearer) return;
  Storage.removeItemSync(SENT);
  await request("/push-devices", { method: "DELETE", token: bearer, body: { token } }).catch(() => {});
}

/**
 * A notification pressed (the app open, behind, or closed): `go` gets its
 * data — `type` "chat" (chat_id) or "notification" (notification_id,
 * event_type, entity_type, entity_id, action_url, body).
 */
export function onPushPressed(go) {
  if (!N) return () => {};
  const seen = new Set();
  const take = (response) => {
    const req = response?.notification?.request;
    if (!req || seen.has(req.identifier)) return;
    seen.add(req.identifier);
    go({ ...(req.content?.data ?? {}), title: req.content?.title ?? "" });
  };
  // Opened from a notification while the app was closed.
  N.getLastNotificationResponseAsync()
    .then(take)
    .catch(() => {});
  const sub = N.addNotificationResponseReceivedListener(take);

  return () => sub.remove();
}
