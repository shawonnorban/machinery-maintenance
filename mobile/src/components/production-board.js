/**
 * Production (user, 2026-11-28; the demo picture agreed): the day's flow —
 * cutting → sewing → quality, each with its ring, pass of target and DHU, and
 * what waits between —, then the jobs on the floor with their stage and how
 * far cut, sewn and passed, then the lines of a section, then the day's top
 * defects. Read from Quality Tally's own dashboard and job flow, each shown
 * only to who may read it.
 */
import { useCallback, useState } from "react";
import { Pressable, View } from "react-native";
import { router, useFocusEffect } from "expo-router";
import Svg, { Circle } from "react-native-svg";
import { ChevronRight } from "lucide-react-native";
import { Text } from "./ui";
import { TileIcon } from "./tile-icon";
import { HomeSection } from "./home-premium";
import { useAccess, useLoad } from "./manage";
import { currentLocale, t } from "../lib/i18n";
import { useSession } from "../lib/session";
import { accents, fonts, space } from "../theme/tokens";
import { shadow, useColors } from "../theme/theme";

const pm = (key, params) => t("mobile", `pb.${key}`, params);
const q = (key, params) => t("qtally", key, params);
const n0 = (v) => Number(v ?? 0).toLocaleString("en-US");
const SECTIONS = ["CUTTING", "SEWING", "QUALITY"];
const SECTION_IMAGE = { CUTTING: "cutting", SEWING: "sewing", QUALITY: "quality" };
const SECTION_COLOR = { CUTTING: accents.teal, SEWING: accents.blue, QUALITY: accents.green };
const STAGE = { CUTTING: ["#DBEAFE", "#1D4ED8"], CHALLAN: ["#FEF3C7", "#92400E"], SEWING: ["#E0E7FF", "#4338CA"], QUALITY: ["#FFEDD5", "#C2410C"], DONE: ["#DCFCE7", "#15803D"] };
const dhuColor = (d) => (d === null || d === undefined ? "#64748B" : d > 8 ? "#DC2626" : d > 5 ? "#D97706" : "#16A34A");

export function ProductionBoard({ date }) {
  const { session } = useSession();
  const access = useAccess();
  const perms = session?.permissions ?? [];
  const all = perms.includes("qtally.view");
  const seen = access.map((a) => a.section);
  const [tab, setTab] = useState(seen.includes("SEWING") ? "SEWING" : (seen[0] ?? "SEWING"));

  const dAll = useLoad(all ? `/quality-tally/dashboard?date=${date}` : null, [date]);
  const dC = useLoad(!all && seen.includes("CUTTING") ? `/quality-tally/dashboard?section=CUTTING&date=${date}` : null, [date]);
  const dS = useLoad(!all && seen.includes("SEWING") ? `/quality-tally/dashboard?section=SEWING&date=${date}` : null, [date]);
  const dQ = useLoad(!all && seen.includes("QUALITY") ? `/quality-tally/dashboard?section=QUALITY&date=${date}` : null, [date]);
  const flow = useLoad(all ? "/quality-tally/flow" : null);
  const [allJobs, setAllJobs] = useState(false);

  useFocusEffect(
    useCallback(() => {
      [dAll, dC, dS, dQ, flow].forEach((l) => l.reload());
      // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [date]),
  );

  const per = { CUTTING: dC, SEWING: dS, QUALITY: dQ };
  const of = (s) => (all ? dAll.data : per[s].data);
  const sec = (s) => of(s)?.sections?.[s] ?? null;
  const rows = (s) => (of(s)?.rows ?? []).filter((r) => r.section === s);
  const defects = (s) => (of(s)?.top_defects ?? []).filter((d) => d.section === s).slice(0, 5);
  const jobs = (Array.isArray(flow.data) ? flow.data : []).filter((j) => j.stage?.stage !== "DONE" || j.quality?.pass > 0);
  const waitSew = jobs.reduce((n, j) => n + (j.sewing?.waiting ?? 0), 0);
  const waitQual = jobs.reduce((n, j) => n + (j.quality?.waiting ?? 0), 0);
  const bn = currentLocale() === "bn";

  // Each line of the chosen section: its jobs' targets and passes together, DHU over all it checked.
  const lines = Object.values(
    rows(tab).reduce((acc, r) => {
      const k = r.line_id;
      const a = acc[k] ?? { key: k, line: r.line_code ?? r.line, jobs: [], target: 0, pass: 0, checked: 0, tags: 0 };
      a.jobs.push([r.job_no, r.buyer_name].filter(Boolean).join(" · "));
      a.target += r.target ?? 0;
      a.pass += r.pass ?? 0;
      a.checked += r.checked ?? 0;
      a.tags += r.defect_tags ?? 0;
      acc[k] = a;
      return acc;
    }, {}),
  );

  if (!seen.length) return null;

  return (
    <>
      {/* a) The day's flow. */}
      <Card>
        <View style={{ flexDirection: "row", alignItems: "center", marginBottom: space[2] }}>
          <Text style={{ flex: 1, fontFamily: fonts.bold, fontSize: 15 }}>{pm("flow")}</Text>
          {all && (waitSew || waitQual) ? (
            <Text style={{ fontSize: 10.5, fontFamily: fonts.semibold, color: "#B45309" }}>{`● ${pm("waiting_legend")}`}</Text>
          ) : null}
        </View>
        <View style={{ flexDirection: "row", alignItems: "center" }}>
          {SECTIONS.filter((s) => seen.includes(s)).map((s, i, list) => {
            const d = sec(s);
            const pct = d?.achievement ?? 0;
            const wait = s === "CUTTING" ? waitSew : s === "SEWING" ? waitQual : null;
            return (
              <View key={s} style={{ flex: 1, flexDirection: "row", alignItems: "center" }}>
                <FlowCard section={s} pass={d?.pass} target={d?.target} pct={pct} dhu={d?.dhu} />
                {i < list.length - 1 ? (
                  <View style={{ width: 16, alignItems: "center" }}>
                    <ChevronRight size={16} color="#94A3B8" />
                    {all && wait ? (
                      <View style={{ position: "absolute", top: 20, minWidth: 22, paddingHorizontal: 4, paddingVertical: 1, borderRadius: 99, backgroundColor: "#FEF3C7", alignItems: "center" }}>
                        <Text style={{ fontSize: 10, fontFamily: fonts.bold, color: "#B45309" }}>{n0(wait)}</Text>
                      </View>
                    ) : null}
                  </View>
                ) : null}
              </View>
            );
          })}
        </View>
      </Card>

      {/* b) The jobs on the floor. */}
      {all && jobs.length ? (
        <>
          <HomeSection title={pm("jobs")} />
          {(allJobs ? jobs : jobs.slice(0, 4)).map((j) => (
            <JobCard key={j.job_id} job={j} />
          ))}
          {jobs.length > 4 ? (
            <Pressable onPress={() => setAllJobs(!allJobs)} style={{ alignSelf: "center", paddingVertical: space[1] }}>
              <Text style={{ color: "#2563EB", fontFamily: fonts.semibold }}>{allJobs ? pm("fewer") : pm("all_jobs", { n: jobs.length })}</Text>
            </Pressable>
          ) : null}
        </>
      ) : null}

      {/* c) The lines of a section. */}
      <HomeSection title={pm("lines")} />
      {seen.length > 1 ? <Tabs value={tab} options={seen} onChange={setTab} /> : null}
      {lines.length === 0 ? <Text tone="foregroundMuted">{pm("no_lines")}</Text> : null}
      <View style={{ flexDirection: "row", flexWrap: "wrap", gap: space[3] }}>
        {lines.map((l) => (
          <LineCard key={l.key} line={l} section={tab} />
        ))}
      </View>

      {/* d) The day's top defects in the section. */}
      {defects(tab).length ? (
        <>
          <HomeSection title={pm("top_defects")} />
          <Card>
            {defects(tab).map((d, i, list) => (
              <View key={d.code} style={{ flexDirection: "row", alignItems: "center", gap: space[2], paddingVertical: 5 }}>
                <Text style={{ width: 110, fontSize: 12.5, fontFamily: fonts.semibold }} numberOfLines={1}>
                  {bn && d.name_bn ? d.name_bn : d.name}
                </Text>
                <View style={{ flex: 1, height: 8, borderRadius: 4, backgroundColor: "#EEF2F7", overflow: "hidden" }}>
                  <View style={{ width: `${(d.count / list[0].count) * 100}%`, height: 8, borderRadius: 4, backgroundColor: i < 2 ? "#F97316" : i < 3 ? "#FB923C" : "#FDBA74" }} />
                </View>
                <Text style={{ width: 28, textAlign: "right", fontFamily: fonts.bold, fontSize: 12.5 }}>{n0(d.count)}</Text>
              </View>
            ))}
          </Card>
        </>
      ) : null}
    </>
  );
}

function Card({ children, style }) {
  const colors = useColors();
  return <View style={[{ padding: space[3], borderRadius: 18, borderWidth: 1, borderColor: colors.border, backgroundColor: colors.surface }, shadow(colors), style]}>{children}</View>;
}

function Ring({ pct, color, size = 62 }) {
  const stroke = 7;
  const r = (size - stroke) / 2;
  const c = 2 * Math.PI * r;
  const p = Math.max(0, Math.min(100, Number(pct ?? 0)));

  return (
    <View style={{ width: size, height: size, alignItems: "center", justifyContent: "center" }}>
      <Svg width={size} height={size} style={{ position: "absolute", transform: [{ rotate: "-90deg" }] }}>
        <Circle cx={size / 2} cy={size / 2} r={r} stroke="#EEF2F7" strokeWidth={stroke} fill="none" />
        {p > 0 ? <Circle cx={size / 2} cy={size / 2} r={r} stroke={color} strokeWidth={stroke} fill="none" strokeDasharray={`${(c * p) / 100} ${c}`} strokeLinecap="round" /> : null}
      </Svg>
      <Text style={{ fontFamily: fonts.bold, fontSize: 14 }}>{`${Math.round(p)}%`}</Text>
    </View>
  );
}

function FlowCard({ section, pass, target, pct, dhu }) {
  const colors = useColors();
  return (
    <View style={{ flex: 1, alignItems: "center", paddingVertical: space[2], paddingHorizontal: 4, borderRadius: 14, borderWidth: 1, borderColor: colors.border, backgroundColor: colors.surface, gap: 3 }}>
      <TileIcon image={SECTION_IMAGE[section]} size={28} lift={false} />
      <Text style={{ fontSize: 11.5, fontFamily: fonts.bold }}>{q(`section.${section}`)}</Text>
      <Ring pct={pct} color={SECTION_COLOR[section]} />
      <Text style={{ fontSize: 11 }} tone="foregroundMuted">
        <Text style={{ fontFamily: fonts.bold, fontSize: 11 }}>{n0(pass)}</Text>
        {` / ${n0(target)}`}
      </Text>
      <View style={{ paddingHorizontal: 6, paddingVertical: 2, borderRadius: 99, backgroundColor: `${dhuColor(dhu)}1f` }}>
        <Text style={{ fontSize: 10, fontFamily: fonts.bold, color: dhuColor(dhu) }}>{`DHU ${dhu === null || dhu === undefined ? "0.0" : Number(dhu).toFixed(1)}%`}</Text>
      </View>
    </View>
  );
}

function JobCard({ job }) {
  const order = job.order_qty || 1;
  const st = job.stage?.stage ?? "CUTTING";
  const bars = [
    [pm("cut"), job.cutting?.pieces ?? 0, accents.teal],
    [pm("sewn"), job.sewing?.pass ?? 0, accents.blue],
    [pm("passed"), job.quality?.pass ?? 0, accents.green],
  ];

  return (
    <Card style={{ gap: 6 }}>
      <View style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
        <Text style={{ flex: 1, fontFamily: fonts.bold, fontSize: 14.5 }} numberOfLines={1}>
          {job.job_no}
        </Text>
        <View style={{ paddingHorizontal: 9, paddingVertical: 3, borderRadius: 99, backgroundColor: STAGE[st]?.[0] }}>
          <Text style={{ fontSize: 10.5, fontFamily: fonts.bold, color: STAGE[st]?.[1] }}>{q(`stage.${st}`)}</Text>
        </View>
      </View>
      <Text tone="foregroundMuted" style={{ fontSize: 11.5 }} numberOfLines={1}>
        {[job.buyer, job.style, job.color, `${pm("order")} ${n0(job.order_qty)}`].filter(Boolean).join(" · ")}
      </Text>
      {bars.map(([label, v, color]) => (
        <View key={label} style={{ flexDirection: "row", alignItems: "center", gap: space[2] }}>
          <Text style={{ width: 48, fontSize: 10.5, fontFamily: fonts.bold }} tone="foregroundMuted">
            {label}
          </Text>
          <View style={{ flex: 1, height: 6, borderRadius: 3, backgroundColor: "#EEF2F7", overflow: "hidden" }}>
            <View style={{ width: `${Math.min(100, (v / order) * 100)}%`, height: 6, borderRadius: 3, backgroundColor: color }} />
          </View>
          <Text style={{ width: 64, textAlign: "right", fontSize: 10.5, fontFamily: fonts.bold }}>{v >= order ? `${n0(v)} ✓` : n0(v)}</Text>
        </View>
      ))}
    </Card>
  );
}

function LineCard({ line, section }) {
  const colors = useColors();
  const pct = line.target ? (line.pass / line.target) * 100 : 0;
  const dhu = line.checked ? (line.tags / line.checked) * 100 : null;
  const behind = line.target && pct < 50;

  return (
    <Pressable
      onPress={() => router.push({ pathname: "/manage/history", params: { section } })}
      style={({ pressed }) => [{ flexBasis: "47%", flexGrow: 1, padding: space[3], borderRadius: 14, borderWidth: 1, borderColor: colors.border, backgroundColor: pressed ? colors.surfaceMuted : colors.surface }, shadow(colors)]}
    >
      <View style={{ flexDirection: "row", alignItems: "center", justifyContent: "space-between" }}>
        <Text style={{ fontFamily: fonts.bold, fontSize: 13 }} numberOfLines={1}>
          {line.line}
        </Text>
        <Text style={{ fontSize: 11, fontFamily: fonts.bold, color: dhuColor(dhu) }}>{`● ${dhu === null ? "0.0" : dhu.toFixed(1)}%`}</Text>
      </View>
      <Text tone="foregroundMuted" style={{ fontSize: 10.5 }} numberOfLines={1}>
        {line.jobs.join(", ")}
      </Text>
      <View style={{ height: 6, borderRadius: 3, backgroundColor: "#EEF2F7", overflow: "hidden", marginTop: 8 }}>
        <View style={{ width: `${Math.min(100, pct)}%`, height: 6, borderRadius: 3, backgroundColor: behind ? "#DC2626" : SECTION_COLOR[section] }} />
      </View>
      <View style={{ flexDirection: "row", justifyContent: "space-between", marginTop: 8 }}>
        {[
          [q("kpi.target"), n0(line.target)],
          [q("kpi.pass"), n0(line.pass)],
          [pm("achv"), `${Math.round(pct)}%`],
        ].map(([k, v]) => (
          <View key={k}>
            <Text tone="foregroundMuted" style={{ fontSize: 10.5 }}>
              {k}
            </Text>
            <Text style={{ fontFamily: fonts.bold, fontSize: 15 }}>{v}</Text>
          </View>
        ))}
      </View>
    </Pressable>
  );
}

function Tabs({ value, options, onChange }) {
  const colors = useColors();
  return (
    <View style={{ flexDirection: "row", backgroundColor: colors.surfaceMuted, borderRadius: 12, padding: 4 }}>
      {options.map((o) => (
        <Pressable key={o} onPress={() => onChange(o)} style={[{ flex: 1, alignItems: "center", paddingVertical: 7, borderRadius: 9 }, value === o ? [{ backgroundColor: colors.surface }, shadow(colors)] : null]}>
          <Text style={{ fontSize: 12.5, fontFamily: fonts.bold, color: value === o ? colors.brand : colors.foregroundMuted }}>{q(`section.${o}`)}</Text>
        </Pressable>
      ))}
    </View>
  );
}
