/**
 * Support (user, 2026-11-28: "ইউসার তার কাঙ্ক্ষিত সমস্যা লিখে পাঠাবে। মেসেজটি
 * দেখবে সাপোর্ট টিম (Super Admin)"): the person writes what is wrong and
 * sends it; the platform's support team reads it in Platform → Support and
 * answers there. Their own requests are listed here, newest first, with the
 * team's answers. The same tickets as the web's Support → Tickets.
 */
import { useState } from "react";
import { Pressable, View } from "react-native";
import { router } from "expo-router";
import { LifeBuoy, MessageCircle, Send } from "lucide-react-native";
import { Alert, Button, Card, Chip, Input, Screen, Text } from "../../components/ui";
import { PageHero } from "../../components/hero";
import { Toast } from "../../components/tally";
import { usePages } from "../../components/machinery";
import { dateTimeOf } from "../../lib/clock";
import { STATUS_TONE, st } from "../../components/support";
import { useSession } from "../../lib/session";
import { fonts, space } from "../../theme/tokens";
import { useColors } from "../../theme/theme";

const PRIORITIES = ["LOW", "MEDIUM", "HIGH", "URGENT"];

export default function Support() {
  const colors = useColors();
  const { call } = useSession();
  const list = usePages("/support/tickets");
  const [subject, setSubject] = useState("");
  const [body, setBody] = useState("");
  const [priority, setPriority] = useState("MEDIUM");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [notice, setNotice] = useState(null);

  const send = async () => {
    if (!subject.trim() || !body.trim()) {
      setError(st("fill_both"));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const made = await call("/support/tickets", { method: "POST", body: { subject: subject.trim(), body: body.trim(), priority } });
      setSubject("");
      setBody("");
      setPriority("MEDIUM");
      setNotice({ tone: "success", text: st("sent") });
      list.reload();
      router.push({ pathname: "/support/[id]", params: { id: made.id } });
    } catch (e) {
      setError(e.errors ? Object.values(e.errors)[0]?.[0] ?? e.message : e.message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <View style={{ flex: 1 }}>
      <Screen bleed header={<PageHero title={st("title")} image="about" onBack={() => router.back()} />}>
        {/* Write to the support team. */}
        <Card style={{ gap: space[3] }}>
          <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
            <LifeBuoy size={20} color={colors.brand} />
            <Text variant="sectionTitle" style={{ flex: 1 }}>
              {st("new")}
            </Text>
          </View>
          <Text variant="small" tone="foregroundMuted">
            {st("new_hint")}
          </Text>
          {error ? <Alert>{error}</Alert> : null}
          <Input label={`${st("subject")} *`} value={subject} onChangeText={setSubject} maxLength={255} />
          <Input label={`${st("body")} *`} value={body} onChangeText={setBody} multiline maxLength={5000} hint={st("body_hint")} />
          <View style={{ gap: space[2] }}>
            <Text variant="label">{st("priority")}</Text>
            <View style={{ flexDirection: "row", flexWrap: "wrap", gap: space[2] }}>
              {PRIORITIES.map((p) => (
                <Chip key={p} on={priority === p} onPress={() => setPriority(p)}>
                  {st(`p_${p}`)}
                </Chip>
              ))}
            </View>
          </View>
          <Button icon={Send} loading={busy} disabled={!subject.trim() || !body.trim()} onPress={send}>
            {st("send")}
          </Button>
        </Card>

        {/* What they asked before, and where it stands. */}
        <Text variant="sectionTitle" style={{ marginTop: space[2] }}>
          {st("mine")}
        </Text>
        {list.error ? <Alert>{list.error}</Alert> : null}
        {list.rows?.length === 0 ? <Text tone="foregroundMuted">{st("none")}</Text> : null}
        {(list.rows ?? []).map((tk) => {
          const tone = STATUS_TONE[tk.status] ?? STATUS_TONE.CLOSED;
          return (
            <Pressable key={tk.id} onPress={() => router.push({ pathname: "/support/[id]", params: { id: tk.id } })}>
              <Card style={{ gap: space[1] }}>
                <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
                  <MessageCircle size={18} color={colors.brand} />
                  <Text style={{ flex: 1, fontFamily: fonts.semibold, fontSize: 14 }} numberOfLines={2}>
                    {tk.subject}
                  </Text>
                  <View style={{ paddingHorizontal: 8, paddingVertical: 3, borderRadius: 99, backgroundColor: tone[0] }}>
                    <Text style={{ fontSize: 11, fontFamily: fonts.bold, color: tone[1] }}>{st(`s_${tk.status}`)}</Text>
                  </View>
                </View>
                <Text variant="small" tone="foregroundMuted">
                  {[tk.opener?.name, dateTimeOf(tk.last_message_at)].filter(Boolean).join(" · ")}
                </Text>
              </Card>
            </Pressable>
          );
        })}
        {list.more ? (
          <Button variant="outline" onPress={list.more}>
            {st("more")}
          </Button>
        ) : null}
      </Screen>
      <Toast notice={notice} onClose={() => setNotice(null)} />
    </View>
  );
}
