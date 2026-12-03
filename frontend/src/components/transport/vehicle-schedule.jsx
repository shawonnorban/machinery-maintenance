"use client";

import { useState, useTransition } from "react";
import { ChevronLeft, ChevronRight, Phone, Wrench } from "lucide-react";
import { cn } from "@/lib/utils";
import { DatePicker } from "@/components/ui/date-picker";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { schedule as loadSchedule } from "@/app/(app)/transport/[screen]/actions";
import { hm, when } from "./shared";

/** The board's columns, left to right, and their colours. */
const COLUMNS = [
  { state: "ON_TRIP", tone: "border-t-warning", dot: "bg-warning" },
  { state: "ASSIGNED", tone: "border-t-info", dot: "bg-info" },
  { state: "FREE", tone: "border-t-success", dot: "bg-success" },
  { state: "MAINTENANCE", tone: "border-t-danger", dot: "bg-danger" },
];
const TRIP_TONE = { SCHEDULED: "bg-info-subtle text-info", STARTED: "bg-warning-subtle text-warning", COMPLETED: "bg-success-subtle text-success" };

/** "2026-12-05" moved by `days`. */
function shift(day, days) {
  const [y, m, d] = day.split("-").map(Number);
  const date = new Date(y, m - 1, d + days);
  const pad = (n) => String(n).padStart(2, "0");
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/** One vehicle: its number and name, its driver and phone, and the day's trips (time, number, where). */
function VehicleCard({ v, t }) {
  return (
    <article className="rounded-md border border-border bg-surface p-3 text-sm shadow-xs">
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="font-mono text-[13px] font-semibold">{v.reg_no}</p>
          <p className="truncate text-xs text-foreground-muted">
            {v.name}
            {v.seats ? ` · ${t("trip.seats", { n: v.seats })}` : ""}
            {v.ownership === "RENTAL" ? ` · ${t("opt.ownership.RENTAL")}` : ""}
          </p>
        </div>
        {v.done ? <span className="shrink-0 rounded-full bg-success-subtle px-2 py-0.5 text-[11px] font-semibold text-success">{t("sched.done_n", { n: v.done })}</span> : null}
      </div>
      {v.driver ? (
        <p className="mt-2 flex items-center gap-1.5 text-xs">
          <span className="truncate">{v.driver}</span>
          {v.driver_phone ? (
            <a href={`tel:${v.driver_phone}`} className="inline-flex shrink-0 items-center gap-1 text-brand hover:underline">
              <Phone className="size-3" /> {v.driver_phone}
            </a>
          ) : null}
        </p>
      ) : (
        <p className="mt-2 text-xs text-warning">{t("trip.no_own_driver")}</p>
      )}
      {v.job ? (
        <p className="mt-2 flex items-start gap-1.5 rounded bg-danger-subtle px-2 py-1 text-xs text-danger">
          <Wrench className="mt-0.5 size-3 shrink-0" />
          <span>
            <span className="font-mono font-semibold">{v.job.job_no}</span> · {v.job.problem} · {t("sched.days_out", { n: v.job.days })}
          </span>
        </p>
      ) : null}
      {v.trips.length ? (
        <ul className="mt-2 flex flex-col gap-1">
          {v.trips.map((trip) => (
            <li key={trip.trip_no} className={cn("flex items-center gap-2 rounded px-2 py-1 text-xs", TRIP_TONE[trip.status] ?? "bg-surface-muted")} title={`${trip.trip_no} · ${trip.driver ?? ""} · ${trip.destination ?? ""}`}>
              <span className="shrink-0 font-semibold tabular-nums">{hm(trip.start)}</span>
              <span className="shrink-0 font-mono">{trip.trip_no.replace(/^TP-\d{4}-/, "#")}</span>
              <span className="min-w-0 truncate">→ {trip.destination ?? "—"}</span>
            </li>
          ))}
        </ul>
      ) : null}
    </article>
  );
}

/**
 * Transport → Vehicle Schedule (AnnotechERP 39; user, 2026-12-02: "a board
 * by state"). One day's vehicles in four columns — on a trip now, given for
 * later today, free, in maintenance — each card with its driver and phone,
 * the day's trips (time, number, where) and, out of service, the open job.
 * Which vehicle is free is seen at a glance before giving one. Under it each
 * driver's duty hours that day against his type's limit (over it in red; it
 * only warns).
 *
 * @param {{ initial: object }} props
 */
function VehicleSchedule({ initial }) {
  const t = useT("transport");
  const toast = useToastManager();
  const [data, setData] = useState(initial);
  // The day picked, ahead of its rows: quick "day after" clicks count from it, not from the last load.
  const [day, setDay] = useState(initial.date);
  const [query, setQuery] = useState("");
  const [pending, startTransition] = useTransition();

  function go(next) {
    if (!next) return;
    setDay(next);
    startTransition(async () => {
      const result = await loadSchedule(next);
      if (result.status === "ok") setData(result.data);
      else toast.add({ title: result.message, type: "danger" });
    });
  }

  const match = (v) => !query || `${v.reg_no} ${v.name} ${v.driver ?? ""}`.toLowerCase().includes(query.toLowerCase());
  const byState = Object.fromEntries(COLUMNS.map((c) => [c.state, data.vehicles.filter((v) => v.state === c.state && match(v))]));

  return (
    <div className={cn("flex flex-col gap-4 transition-opacity", pending && "opacity-60")} aria-busy={pending || undefined}>
      <section className="flex flex-wrap items-end gap-3 rounded-lg border border-border bg-surface p-4">
        <div className="flex items-end gap-2">
          <Button variant="outline" size="icon" onClick={() => go(shift(day, -1))} aria-label={t("sched.prev")}>
            <ChevronLeft />
          </Button>
          <label className="flex w-48 flex-col gap-1.5 text-[13px] font-semibold">
            {t("sched.date")}
            <DatePicker value={day} onChange={go} />
          </label>
          <Button variant="outline" size="icon" onClick={() => go(shift(day, 1))} aria-label={t("sched.next")}>
            <ChevronRight />
          </Button>
        </div>
        <label className="flex min-w-48 flex-1 flex-col gap-1.5 text-[13px] font-semibold">
          {t("sched.search")}
          <Input value={query} onChange={(e) => setQuery(e.target.value)} placeholder={t("sched.search_hint")} />
        </label>
        <p className="text-sm text-foreground-muted">{t("sched.total", { n: data.summary.vehicles, trips: data.summary.trips, date: when(data.date) })}</p>
      </section>

      <div className="grid gap-4 lg:grid-cols-4">
        {COLUMNS.map((c) => (
          <section key={c.state} className={cn("flex min-w-0 flex-col rounded-lg border border-t-4 border-border bg-surface-muted/40", c.tone)}>
            <header className="flex items-center justify-between border-b border-border px-3 py-2.5">
              <h3 className="flex items-center gap-2 text-sm font-semibold">
                <span className={cn("size-2 rounded-full", c.dot)} />
                {t(`sched.state.${c.state}`)}
              </h3>
              <span className="rounded-full bg-surface px-2 py-0.5 text-xs font-semibold tabular-nums">{byState[c.state].length}</span>
            </header>
            <div className="flex max-h-[70vh] flex-col gap-2 overflow-y-auto p-3">
              {byState[c.state].length === 0 ? <p className="py-6 text-center text-xs text-foreground-muted">{t("sched.none")}</p> : null}
              {byState[c.state].map((v) => (
                <VehicleCard key={v.id} v={v} t={t} />
              ))}
            </div>
          </section>
        ))}
      </div>

      <section className="overflow-x-auto rounded-lg border border-border bg-surface">
        <p className="border-b border-border px-4 py-3 text-base font-semibold">{t("sched.drivers")}</p>
        {data.drivers.length === 0 ? <p className="px-4 py-6 text-center text-sm text-foreground-muted">{t("sched.no_drivers")}</p> : null}
        <table className="w-full text-sm">
          <tbody>
            {data.drivers.map((d) => (
              <tr key={d.driver_code} className="border-b border-border last:border-0">
                <td className="px-4 py-2 font-medium">{d.driver}</td>
                <td className="px-4 py-2 text-foreground-muted">{t(`opt.driver_type.${d.driver_type}`)}</td>
                <td className="px-4 py-2 tabular-nums">{t("sched.trips_n", { n: d.trips })}</td>
                <td className={cn("px-4 py-2 tabular-nums", d.over && "font-semibold text-danger")}>{t("sched.duty", { hours: d.duty_hours, limit: d.limit })}</td>
                <td className="px-4 py-2 text-foreground-muted">{d.blocks.map((b) => `${hm(b.start)}–${hm(b.end)}`).join(", ")}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </div>
  );
}

export { VehicleSchedule };
