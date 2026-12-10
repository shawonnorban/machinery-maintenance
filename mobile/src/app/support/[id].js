/**
 * One support request (user, 2026-11-28): what was written, the support
 * team's answers and the person's own follow-ups, newest at the bottom, and a
 * box to write back while it is open.
 */
import { useState } from "react";
import { View } from "react-native";
import { router, useLocalSearchParams } from "expo-router";
import { Send } from "lucide-react-native";
import { Alert, Button, Card, Input, Screen, Text } from "../../components/ui";
import { PageHero } from "../../components/hero";
import { LoadState, useLoad } from "../../components/manage";
import { dateTimeOf } from "../../lib/clock";
import { useSession } from "../../lib/session";
import { fonts, space } from "../../theme/tokens";
import { useColors } from "../../theme/theme";
import { STATUS_TONE, st } from "../../components/support";

export default function Ticket() {
  const colors = useColors();
  const { id } = useLocalSearchParams();
  const { call } = useSession();
  const load = useLoad(`/support/tickets/${id}`, [id]);
  const tk = load.data;
  const [reply, setReply] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  const send = async () => {
    if (!reply.trim()) return;
    setBusy(true);
    setError(null);
    try {
      await call(`/support/tickets/${id}/reply`, { method: "POST", body: { body: reply.trim() } });
      setReply("");
      load.reload();
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  };

  const tone = STATUS_TONE[tk?.status] ?? STATUS_TONE.CLOSED;

  return (
    <Screen bleed header={<PageHero title={st("ticket")} image="about" onBack={() => router.back()} />}>
      <LoadState {...load} />
      {tk ? (
        <>
          <Card style={{ gap: space[2] }}>
            <Text variant="sectionTitle">{tk.subject}</Text>
            <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
              <View style={{ paddingHorizontal: 8, paddingVertical: 3, borderRadius: 99, backgroundColor: tone[0] }}>
                <Text style={{ fontSize: 11, fontFamily: fonts.bold, color: tone[1] }}>{st(`s_${tk.status}`)}</Text>
              </View>
              <Text variant="small" tone="foregroundMuted">
                {st(`p_${tk.priority}`)}
              </Text>
            </View>
          </Card>

          {(tk.messages ?? []).map((msg) => {
            const team = msg.author_is_platform;
            return (
              <View key={msg.id} style={{ alignItems: team ? "flex-start" : "flex-end" }}>
                <View style={{ maxWidth: "88%", padding: space[3], borderRadius: 16, borderTopLeftRadius: team ? 4 : 16, borderTopRightRadius: team ? 16 : 4, backgroundColor: team ? colors.surface : "#DBEAFE", borderWidth: 1, borderColor: team ? colors.border : "#BFDBFE", gap: 4 }}>
                  <Text style={{ fontSize: 11.5, fontFamily: fonts.bold, color: team ? "#0D9488" : "#1D4ED8" }}>{team ? st("team") : (msg.author?.name ?? st("you"))}</Text>
                  <Text style={{ fontSize: 14, lineHeight: 20 }}>{msg.body}</Text>
                  <Text variant="small" tone="foregroundMuted" style={{ fontSize: 10.5 }}>
                    {dateTimeOf(msg.created_at)}
                  </Text>
                </View>
              </View>
            );
          })}

          {tk.is_open ? (
            <Card style={{ gap: space[2] }}>
              {error ? <Alert>{error}</Alert> : null}
              <Input label={st("reply")} value={reply} onChangeText={setReply} multiline maxLength={5000} />
              <Button icon={Send} loading={busy} disabled={!reply.trim()} onPress={send}>
                {st("send_reply")}
              </Button>
            </Card>
          ) : (
            <Text tone="foregroundMuted" style={{ textAlign: "center" }}>
              {st("closed_note")}
            </Text>
          )}
        </>
      ) : null}
    </Screen>
  );
}
