/**
 * Reports (user, 2026-11-28: cutting, sewing and quality for now, other
 * modules later): a section, a day, a line and (if wanted) a job — the
 * hourly defect report of that line's day, viewed here and exported to Excel
 * in the factory's own layout (headers and column widths fixed).
 */
import { useState } from "react";
import { ScrollView, View } from "react-native";
import { router } from "expo-router";
import { FileSpreadsheet, Search } from "lucide-react-native";
import { Alert, Button, Card, Screen, Select, Text } from "../components/ui";
import { PageHero } from "../components/hero";
import { JobOption, Option, Sheet, Toast, jobLine } from "../components/tally";
import { DateBar, LoadState, todayDhaka, useAccess, useLoad } from "../components/manage";
import { saveFile } from "../components/chat/parts";
import { t } from "../lib/i18n";
import { useSession } from "../lib/session";
import { fonts, space } from "../theme/tokens";
import { useColors } from "../theme/theme";

const rt = (key, params) => t("mobile", `rep.${key}`, params);
const q = (key, params) => t("qtally", key, params);

export default function Reports() {
  const colors = useColors();
  const { call, bearer } = useSession();
  const access = useAccess();
  const sections = access.map((a) => a.section);
  const [section, setSection] = useState(sections.includes("SEWING") ? "SEWING" : (sections[0] ?? "SEWING"));
  const [date, setDate] = useState(todayDhaka());
  const [line, setLine] = useState(null);
  const [job, setJob] = useState(null);
  const [pick, setPick] = useState(null);
  const [report, setReport] = useState(null);
  const [busy, setBusy] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState(null);
  const [notice, setNotice] = useState(null);
  const lookups = useLoad("/quality-tally/lookups");
  const lines = lookups.data?.lines?.[section] ?? [];
  const jobs = lookups.data?.jobs ?? [];
  const query = () => new URLSearchParams(Object.entries({ section, date, line_id: line?.value, job_id: job?.value }).filter(([, v]) => v)).toString();

  const show = async () => {
    setBusy(true);
    setError(null);
    try {
      setReport(await call(`/quality-tally/reports/hourly?${query()}`));
    } catch (e) {
      setError(e.message);
      setReport(null);
    } finally {
      setBusy(false);
    }
  };

  const excel = async () => {
    setSaving(true);
    try {
      const name = `${(line?.label ?? "line").replace(/[^A-Za-z0-9_-]+/g, "-")}-${date}.xlsx`;
      const saved = await saveFile(`/quality-tally/reports/hourly/excel?${query()}`, name, "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", bearer());
      if (saved) setNotice({ tone: "success", text: rt("saved", { name: saved }) });
    } catch (e) {
      setNotice({ tone: "danger", text: e.message });
    } finally {
      setSaving(false);
    }
  };

  const choose = (patch) => {
    setReport(null);
    if ("section" in patch) {
      setSection(patch.section);
      setLine(null);
    }
    if ("date" in patch) setDate(patch.date);
    if ("line" in patch) setLine(patch.line);
    if ("job" in patch) setJob(patch.job);
  };

  return (
    <View style={{ flex: 1 }}>
      <Screen bleed header={<PageHero title={rt("title")} image="review" onBack={() => router.back()} />}>
        <LoadState {...lookups} />
        <Card style={{ gap: space[3] }}>
          <Text variant="sectionTitle">{rt("hourly")}</Text>
          <Text variant="small" tone="foregroundMuted">
            {rt("hourly_hint")}
          </Text>
          {sections.length > 1 ? (
            <View style={{ flexDirection: "row", backgroundColor: colors.surfaceMuted, borderRadius: 12, padding: 4 }}>
              {sections.map((s) => (
                <Text
                  key={s}
                  onPress={() => choose({ section: s })}
                  style={{ flex: 1, textAlign: "center", paddingVertical: 8, borderRadius: 9, overflow: "hidden", fontFamily: fonts.bold, fontSize: 13, color: section === s ? colors.brand : colors.foregroundMuted, backgroundColor: section === s ? colors.surface : "transparent" }}
                >
                  {q(`section.${s}`)}
                </Text>
              ))}
            </View>
          ) : null}
          <DateBar value={date} onChange={(d) => choose({ date: d })} max={todayDhaka()} />
          <Select label={rt("line")} value={line?.label} placeholder={rt("pick_line")} onPress={() => setPick("line")} />
          <Select label={rt("job")} value={job ? jobLine(job.label) : rt("all_jobs")} onPress={() => setPick("job")} />
          {error ? <Alert>{error}</Alert> : null}
          <View style={{ flexDirection: "row", gap: space[2] }}>
            <Button icon={Search} loading={busy} disabled={!line} onPress={show} style={{ flex: 1 }}>
              {rt("view")}
            </Button>
            <Button variant="outline" icon={FileSpreadsheet} loading={saving} disabled={!line} onPress={excel} style={{ flex: 1 }}>
              {rt("excel")}
            </Button>
          </View>
        </Card>

        {report ? <ReportView r={report} /> : null}
      </Screen>

      <Sheet searchable open={pick !== null} onClose={() => setPick(null)} title={pick === "line" ? rt("pick_line") : rt("job")}>
        {pick === "line"
          ? lines.map((l) => (
              <Option
                key={l.value}
                title={l.label}
                on={line?.value === l.value}
                onPress={() => {
                  choose({ line: l });
                  setPick(null);
                }}
              />
            ))
          : [
              <Option
                key="all"
                title={rt("all_jobs")}
                on={!job}
                onPress={() => {
                  choose({ job: null });
                  setPick(null);
                }}
              />,
              ...jobs.map((j) => (
                <JobOption
                  key={j.value}
                  label={j.label}
                  on={job?.value === j.value}
                  onPress={() => {
                    choose({ job: j });
                    setPick(null);
                  }}
                />
              )),
            ]}
      </Sheet>
      <Toast notice={notice} onClose={() => setNotice(null)} />
    </View>
  );
}

const W = { name: 128, code: 52, cell: 50, total: 58 };

/** The report as on paper: its header lines, the defects by hour, the totals under them. */
function ReportView({ r }) {
  const colors = useColors();
  const cell = (v, w, opts = {}) => (
    <Text style={{ width: w, paddingVertical: 6, paddingHorizontal: 4, textAlign: opts.left ? "left" : "center", fontSize: 11.5, fontFamily: opts.bold ? fonts.bold : fonts.regular, color: opts.muted && !v ? colors.foregroundSubtle : colors.foreground, borderRightWidth: 1, borderColor: colors.border }} numberOfLines={opts.left ? 2 : 1}>
      {v === null || v === undefined ? "" : String(v)}
    </Text>
  );
  const row = (key, first, code, values, total, opts = {}) => (
    <View key={key} style={{ flexDirection: "row", borderBottomWidth: 1, borderColor: colors.border, backgroundColor: opts.shade ? colors.surfaceMuted : opts.head ? "#EEF2FF" : colors.surface }}>
      {cell(first, W.name, { left: true, bold: opts.bold || opts.head })}
      {cell(code, W.code, { bold: opts.head })}
      {values.map((v, i) => (
        <View key={i}>{cell(v, W.cell, { bold: opts.bold || opts.head, muted: !opts.head })}</View>
      ))}
      {cell(total, W.total, { bold: true })}
    </View>
  );

  return (
    <Card style={{ gap: space[2], padding: space[3] }}>
      <Text style={{ fontFamily: fonts.bold, fontSize: 17 }}>{r.title}</Text>
      <Text variant="small">{`${q("hr.date")}: ${r.date_label}`}</Text>
      <Text variant="small" tone="foregroundMuted">
        {r.info}
      </Text>
      <Text variant="small" tone="foregroundMuted">
        {r.started_line}
      </Text>
      <ScrollView horizontal showsHorizontalScrollIndicator>
        <View style={{ borderTopWidth: 1, borderLeftWidth: 1, borderColor: colors.border }}>
          {row(
            "head",
            q("hr.defect_name"),
            q("hr.code"),
            r.hour_labels.map((h) => q("hr.hour_n", { n: h.n })),
            q("hr.total"),
            { head: true },
          )}
          {r.defects.map((d) => row(d.code, d.name, d.code, d.hours, d.total))}
          {r.summary.map((s) => row(s.key, s.label, "", s.hours, s.total, { shade: true, bold: true }))}
        </View>
      </ScrollView>
    </Card>
  );
}
