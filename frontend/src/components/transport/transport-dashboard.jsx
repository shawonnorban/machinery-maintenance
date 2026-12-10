import Link from "next/link";
import { AlertTriangle, CalendarClock, Car, FileWarning, Gauge, HandCoins, IdCard, Inbox, ReceiptText, Route, Siren, Wrench } from "lucide-react";
import { cn } from "@/lib/utils";
import { money, when } from "./shared";

const TONE = { brand: "text-brand", success: "text-success", warning: "text-warning", danger: "text-danger", muted: "text-foreground-muted" };

/** One number that opens the screen behind it. */
function Tile({ href, icon: Icon, label, value, tone = "brand", note }) {
  return (
    <Link href={href} className="flex items-start gap-3 rounded-lg border border-border bg-surface p-4 transition-colors hover:bg-surface-muted">
      <span className={cn("mt-0.5 rounded-md bg-surface-muted p-2", TONE[tone])}>
        <Icon className="size-5" />
      </span>
      <span className="flex min-w-0 flex-col">
        <span className="text-xs font-semibold tracking-wide text-foreground-muted uppercase">{label}</span>
        <span className={cn("text-2xl font-semibold tabular-nums", Number(value) > 0 && tone !== "brand" ? TONE[tone] : "text-foreground")}>{value}</span>
        {note ? <span className="text-xs text-foreground-muted">{note}</span> : null}
      </span>
    </Link>
  );
}

/** A short list of what falls due, with the screen to deal with it. */
function DueList({ title, href, count, rows, empty, render, all }) {
  return (
    <section className="flex flex-col rounded-lg border border-border bg-surface">
      <header className="flex items-center justify-between border-b border-border px-4 py-3">
        <h3 className="text-sm font-semibold">{title}</h3>
        <Link href={href} className="text-xs font-semibold text-brand hover:underline">
          {all} ({count})
        </Link>
      </header>
      {rows.length === 0 ? <p className="px-4 py-6 text-center text-sm text-foreground-muted">{empty}</p> : null}
      <ul className="divide-y divide-border">
        {rows.map((row, i) => (
          <li key={i} className="flex items-center justify-between gap-3 px-4 py-2 text-sm">
            {render(row)}
          </li>
        ))}
      </ul>
    </section>
  );
}

const left = (days, t) => (days < 0 ? <span className="font-semibold text-danger">{t("dash.overdue_by", { n: -days })}</span> : <span className="text-warning">{t("dash.days_left", { n: days })}</span>);

/**
 * Transport → Reports → Dashboard (AnnotechERP 39, step 5): the fleet now
 * (free, on a trip, in maintenance), what waits on someone (requests, today's
 * trips, bills and pay to approve, open advances, unpaid fines, meter
 * changes), what falls due within 30 days (papers, licences, services, open
 * jobs) and the month's cost so far with cost per km. Every number opens its
 * screen.
 *
 * @param {{ data: object, t: Function }} props
 */
function TransportDashboard({ data, t }) {
  const { fleet, waiting, due, month } = data;
  return (
    <div className="flex flex-col gap-4">
      <section className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
        <Tile href="/transport/vehicles" icon={Car} label={t("dash.vehicles")} value={fleet.vehicles} />
        <Tile href="/transport/vehicle-schedule" icon={Car} label={t("dash.available")} value={fleet.available} tone="success" />
        <Tile href="/transport/trips" icon={Route} label={t("dash.on_trip")} value={fleet.on_trip} tone="warning" />
        <Tile href="/transport/maintenance" icon={Wrench} label={t("dash.maintenance")} value={fleet.maintenance} tone="danger" />
        <Tile href="/transport/vehicle-schedule" icon={CalendarClock} label={t("dash.trips_today")} value={waiting.trips_today} />
      </section>

      <section className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <Tile href="/transport/requests" icon={Inbox} label={t("dash.requests")} value={waiting.requests} tone="warning" note={t("dash.requests_note")} />
        <Tile href="/transport/rental-bills" icon={ReceiptText} label={t("dash.to_approve")} value={waiting.rental_bills + waiting.driver_pay} tone="warning" note={t("dash.to_approve_note", { bills: waiting.rental_bills, pay: waiting.driver_pay })} />
        <Tile href="/transport/driver-advances" icon={HandCoins} label={t("dash.advances")} value={waiting.advances} tone="warning" note={money(waiting.advance_amount)} />
        <Tile href="/transport/traffic-fines" icon={Siren} label={t("dash.fines")} value={waiting.fines} tone="danger" />
        <Tile href="/transport/meter-changes" icon={Gauge} label={t("dash.meter_changes")} value={waiting.meter_changes} tone="warning" />
        <Tile href="/transport/vehicle-papers" icon={FileWarning} label={t("dash.papers_due")} value={due.papers_count} tone="danger" />
        <Tile href="/transport/drivers" icon={IdCard} label={t("dash.licences_due")} value={due.licences_count} tone="danger" />
        <Tile href="/transport/service-plans" icon={AlertTriangle} label={t("dash.service_due")} value={due.service_count} tone="warning" />
      </section>

      <section className="rounded-lg border border-border bg-surface p-4">
        <div className="mb-3 flex flex-wrap items-baseline justify-between gap-2">
          <h3 className="text-sm font-semibold">{t("dash.month_title", { from: when(month.from), to: when(month.to) })}</h3>
          <Link href="/transport/cost-report" className="text-xs font-semibold text-brand hover:underline">
            {t("dash.cost_report")}
          </Link>
        </div>
        <div className="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
          <div>
            <p className="text-xs font-semibold text-foreground-muted">{t("rp.total")}</p>
            <p className="text-xl font-semibold tabular-nums">{money(month.total)}</p>
          </div>
          <div>
            <p className="text-xs font-semibold text-foreground-muted">{t("rp.km")}</p>
            <p className="text-xl font-semibold tabular-nums">{Number(month.km).toLocaleString("en-US")}</p>
          </div>
          <div>
            <p className="text-xs font-semibold text-foreground-muted">{t("rp.per_km")}</p>
            <p className="text-xl font-semibold tabular-nums">{month.per_km === null ? "—" : money(month.per_km)}</p>
          </div>
          {["fuel", "maintenance", "rent"].map((k) => (
            <div key={k}>
              <p className="text-xs font-semibold text-foreground-muted">{t(`rp.kind.${k}`)}</p>
              <p className="text-xl font-semibold tabular-nums">{money(month[k])}</p>
            </div>
          ))}
        </div>
      </section>

      <div className="grid gap-4 lg:grid-cols-2">
        <DueList
          title={t("dash.papers_title")}
          href="/transport/vehicle-papers"
          count={due.papers_count}
          rows={due.papers}
          empty={t("dash.none_due")}
          all={t("dash.all")}
          render={(p) => (
            <>
              <span>
                <span className="font-mono font-semibold">{p.reg_no}</span> · {t(`opt.paper.${p.paper_type}`)}
              </span>
              <span className="shrink-0 text-xs">
                {when(p.expiry_date)} · {left(p.days_left, t)}
              </span>
            </>
          )}
        />
        <DueList
          title={t("dash.service_title")}
          href="/transport/service-plans"
          count={due.service_count}
          rows={due.service}
          empty={t("dash.none_due")}
          all={t("dash.all")}
          render={(s) => (
            <>
              <span>
                <span className="font-mono font-semibold">{s.reg_no}</span> · {s.name}
              </span>
              <span className={cn("shrink-0 text-xs font-semibold", s.state === "OVERDUE" ? "text-danger" : "text-warning")}>
                {s.next_km ? `${Number(s.next_km).toLocaleString("en-US")} km` : ""} {s.next_on ? when(s.next_on) : ""} · {t(`opt.state.${s.state}`)}
              </span>
            </>
          )}
        />
        <DueList
          title={t("dash.jobs_title")}
          href="/transport/maintenance"
          count={due.jobs_count}
          rows={due.jobs}
          empty={t("dash.none_open")}
          all={t("dash.all")}
          render={(j) => (
            <>
              <span className="min-w-0 truncate">
                <span className="font-mono font-semibold">{j.job_no}</span> · <span className="font-mono">{j.reg_no}</span> · {j.problem}
              </span>
              <span className="shrink-0 text-xs text-danger">{t("sched.days_out", { n: j.days })}</span>
            </>
          )}
        />
        <DueList
          title={t("dash.licences_title")}
          href="/transport/drivers"
          count={due.licences_count}
          rows={due.licences}
          empty={t("dash.none_due")}
          all={t("dash.all")}
          render={(l) => (
            <>
              <span>{l.driver}</span>
              <span className="shrink-0 text-xs">
                {when(l.expiry_date)} · {left(l.days_left, t)}
              </span>
            </>
          )}
        />
      </div>
    </div>
  );
}

export { TransportDashboard };
