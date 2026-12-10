import Link from "next/link";
import { ExternalLink, FileText, Printer } from "lucide-react";
import { apiFetch } from "@/lib/api-server";
import { PageHeader } from "@/components/layout/page-header";
import { Card, CardHeader, CardTitle, CardBody } from "@/components/ui/card";
import { StatusBadge } from "@/components/ui/status-badge";
import { Alert } from "@/components/ui/alert";
import { buttonVariants } from "@/components/ui/button";
import { DecisionForms } from "@/components/approvals/decision-forms";
import { FormattedDateTime } from "@/components/ui/formatted-date-time";
import { getT } from "@/lib/i18n-server";
import { cn } from "@/lib/utils";
import { approveRequest, rejectRequest } from "./actions";

/*
 * One approval (user, 2026-12-08: the page had gone plain). Opened by the
 * document's number (/approvals/PB-CNA-1226-0008), an old link by its id.
 * The header names the document with its own pages (open, prints); the left
 * says what is being approved — a document that describes itself
 * (approvalDetails: a Pre-Budget's facts, cost breakdown and styles) or the
 * figures frozen when the request was raised — with the decision form when
 * it is this person's turn; the right shows each step (who may sign, who
 * signed, when, with what comment) and the whole history.
 */

const money = (v) => (v === null || v === undefined ? "—" : `${Number(v) < 0 ? "-" : ""}$${Math.abs(Number(v)).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`);
const pct = (v) => (v === null || v === undefined ? "—" : `${Number(v).toFixed(2)}%`);
const qty = (v) => (v === null || v === undefined ? "—" : Number(v).toLocaleString("en-US", { maximumFractionDigits: 2 }));
const cellOf = (kind, v) => (kind === "usd" ? money(v) : kind === "pct" ? pct(v) : kind === "qty" ? qty(v) : (v ?? "—"));

const STATE_TONE = {
  APPROVED: "border-success/40 bg-success/5",
  REJECTED: "border-danger/40 bg-danger/5",
  RETURNED: "border-warning/40 bg-warning/5",
  CURRENT: "border-brand bg-brand-subtle",
  WAITING: "border-border",
  SKIPPED: "border-border opacity-60",
};
const DOT = { APPROVED: "bg-success", REJECTED: "bg-danger", RETURNED: "bg-warning", CURRENT: "bg-brand animate-pulse", WAITING: "bg-border-strong", SKIPPED: "bg-border-strong" };

export default async function ApprovalDetailPage({ params }) {
  const { approvalId } = await params;

  const [approval, me, t] = await Promise.all([apiFetch(`/approval-requests/${encodeURIComponent(decodeURIComponent(approvalId))}`), apiFetch("/auth/me"), getT("approval")]);

  const isPending = approval.status === "PENDING";
  const isOwnRequest = approval.requested_by === me.user?.id;
  const number = approval.entity?.number ?? approval.work_order?.work_order_number ?? t("approval_fallback");
  const d = approval.details;
  const links = d?.links ?? (approval.entity?.url ? [{ label: t("open_document"), url: approval.entity.url, kind: "open" }] : []);
  const stateLabel = (s) => (["APPROVED", "REJECTED", "RETURNED"].includes(s) ? t(`action_${s.toLowerCase()}`) : t(`state_${s.toLowerCase()}`));

  return (
    <>
      <PageHeader
        breadcrumb={[{ label: t("approvals"), href: "/approvals" }, { label: number }]}
        title={number}
        description={approval.entity?.title ?? approval.work_order?.title}
        actions={<StatusBadge status={approval.status} label={t(`status_${approval.status?.toLowerCase()}`)} />}
      />

      {/* Who sent it, where it stands, and the document's own pages. */}
      <div className="mb-4 flex flex-wrap items-center gap-x-6 gap-y-2 rounded-lg border border-border bg-surface px-4 py-3 text-sm">
        <span>
          <span className="text-foreground-muted">{t("requested_by")}: </span>
          <b>{approval.requested_by_name ?? "—"}</b>
        </span>
        <span>
          <span className="text-foreground-muted">{t("requested_at")}: </span>
          <FormattedDateTime value={approval.requested_at} />
        </span>
        <span>
          <span className="text-foreground-muted">{t("progress_label")}: </span>
          {/* While waiting: the step it is at; once decided, how it ended (a request decided without every step signing shows no false "Step 1"). */}
          <b>{isPending ? t("progress", { n: Math.min(approval.current_step ?? 0, approval.total_steps ?? 0), total: approval.total_steps ?? 0 }) : t(`status_${approval.status?.toLowerCase()}`)}</b>
        </span>
        {approval.workflow?.name ? (
          <span className="text-foreground-muted">
            {t("workflow")}: {approval.workflow.name}
          </span>
        ) : null}
        <span className="ml-auto flex flex-wrap gap-2">
          {links.map((l) => (
            <Link key={l.url} href={l.url} target={l.kind === "print" ? "_blank" : undefined} className={buttonVariants({ size: "sm", variant: l.kind === "open" ? "default" : "outline" })}>
              {l.kind === "print" ? <Printer /> : l.kind === "open" ? <ExternalLink /> : <FileText />} {l.label}
            </Link>
          ))}
        </span>
      </div>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-12">
        <div className="flex flex-col gap-4 lg:col-span-8">
          {d?.facts?.length ? (
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
              {d.facts.map((f) => (
                <div key={f.label} className="rounded-lg border border-border bg-surface px-4 py-3">
                  <div className="text-xs text-foreground-muted">{f.label}</div>
                  <div className="mt-0.5 truncate text-base font-semibold tabular-nums" title={f.value ?? ""}>
                    {f.value || "—"}
                  </div>
                </div>
              ))}
            </div>
          ) : (
            <Card>
              <CardHeader>
                <CardTitle>{t("context")}</CardTitle>
              </CardHeader>
              <CardBody>
                <dl className="grid grid-cols-2 gap-y-3 text-sm">
                  {Object.entries(approval.context ?? {}).map(([k, v]) => (
                    <div key={k} className="contents">
                      <dt className="text-foreground-muted capitalize">{k.replace(/_/g, " ")}</dt>
                      <dd className="font-medium text-foreground">{k === "cost" || k === "net_fob" ? `${Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${approval.context?.currency ?? ""}` : String(v ?? "—")}</dd>
                    </div>
                  ))}
                </dl>
                {/* Frozen when the request was raised — an estimate edited afterward would make "what did they actually agree to" unanswerable. */}
                <p className="mt-3 text-xs text-foreground-subtle">{t("frozen_figures_note")}</p>
              </CardBody>
            </Card>
          )}

          {d?.figures ? (
            <Card>
              <CardHeader>
                <CardTitle>{d.figures.title}</CardTitle>
              </CardHeader>
              <CardBody className="p-0">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b border-border bg-surface-muted text-xs text-foreground-muted">
                      <th className="px-4 py-2 text-left font-semibold"> </th>
                      <th className="px-4 py-2 text-right font-semibold">USD</th>
                      <th className="px-4 py-2 text-right font-semibold">{d.figures.base}</th>
                      <th className="w-1/3 px-4 py-2" />
                    </tr>
                  </thead>
                  <tbody>
                    {d.figures.rows.map((r) => (
                      <tr key={r.label} className={cn("border-b border-border last:border-0", r.bold && "bg-surface-muted font-semibold")}>
                        <td className="px-4 py-1.5">{r.label}</td>
                        <td className={cn("px-4 py-1.5 text-right tabular-nums", r.usd < 0 && "text-danger")}>{money(r.usd)}</td>
                        <td className={cn("px-4 py-1.5 text-right tabular-nums", r.pct < 0 && "text-danger")}>{pct(r.pct)}</td>
                        <td className="px-4 py-1.5">
                          {r.pct !== null && r.pct > 0 ? (
                            <div className="h-1.5 rounded-full bg-surface-muted">
                              <div className={cn("h-1.5 rounded-full", r.bold ? "bg-brand" : "bg-brand/50")} style={{ width: `${Math.min(r.pct, 100)}%` }} />
                            </div>
                          ) : null}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </CardBody>
            </Card>
          ) : null}

          {d?.table?.rows?.length ? (
            <Card>
              <CardHeader>
                <CardTitle>
                  {d.table.title} <span className="font-normal text-foreground-muted">({d.table.rows.length})</span>
                </CardTitle>
              </CardHeader>
              <CardBody className="overflow-x-auto p-0">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b border-border bg-surface-muted text-xs text-foreground-muted">
                      {d.table.columns.map((c) => (
                        <th key={c.key} className={cn("px-3 py-2 font-semibold whitespace-nowrap", c.num ? "text-right" : "text-left")}>
                          {c.label}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {d.table.rows.map((r, i) => (
                      <tr key={i} className="border-b border-border last:border-0 odd:bg-surface even:bg-surface-muted/40">
                        {d.table.columns.map((c) => (
                          <td key={c.key} className={cn("px-3 py-1.5", c.num ? "text-right tabular-nums" : "", c.key === d.table.columns[0].key && "font-semibold")}>
                            {cellOf(c.num, r[c.key])}
                          </td>
                        ))}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </CardBody>
            </Card>
          ) : null}

          {approval.can_act ? (
            <Card className="border-brand/40">
              <CardBody>
                <DecisionForms step={approval.current_step} totalSteps={approval.total_steps} approveAction={approveRequest.bind(null, approval.id)} rejectAction={rejectRequest.bind(null, approval.id)} />
              </CardBody>
            </Card>
          ) : isPending ? (
            <Alert variant="info">{isOwnRequest ? t("cannot_approve_own_request") : t("not_your_step")}</Alert>
          ) : null}
        </div>

        <div className="flex flex-col gap-4 lg:col-span-4">
          <Card>
            <CardHeader>
              <CardTitle>{t("workflow")}</CardTitle>
            </CardHeader>
            <CardBody>
              <ol className="relative flex flex-col gap-3">
                {(approval.steps ?? []).map((step) => (
                  <li key={step.step} className={cn("rounded-lg border px-3 py-2", STATE_TONE[step.state] ?? STATE_TONE.WAITING)}>
                    <div className="flex items-center gap-2">
                      <span className={cn("size-2.5 shrink-0 rounded-full", DOT[step.state] ?? DOT.WAITING)} />
                      <span className="font-semibold">
                        {step.step}. {step.name ?? "—"}
                      </span>
                      <span className="ml-auto text-xs font-semibold">{stateLabel(step.state ?? "WAITING")}</span>
                    </div>
                    {step.approvers?.length ? <p className="mt-1 text-xs text-foreground-muted">{t("approvers_label", { names: step.approvers.join(", ") })}</p> : null}
                    {step.by ? (
                      <p className="mt-1 text-xs">
                        <b>{step.by}</b> · <FormattedDateTime value={step.at} />
                      </p>
                    ) : null}
                    {step.comment ? <p className="mt-1 rounded bg-surface px-2 py-1 text-xs italic text-foreground-muted">“{step.comment}”</p> : null}
                  </li>
                ))}
              </ol>
            </CardBody>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{t("history")}</CardTitle>
            </CardHeader>
            <CardBody>
              {(approval.actions ?? []).length === 0 ? (
                <p className="text-sm text-foreground-muted">{t("no_decisions_yet")}</p>
              ) : (
                <ol className="relative ml-1 flex flex-col gap-3 border-l border-border pl-4">
                  {approval.actions.map((action) => (
                    <li key={action.id} className="relative text-sm">
                      <span className={cn("absolute top-1.5 -left-[21px] size-2.5 rounded-full", DOT[action.action] ?? "bg-brand")} />
                      <div className="flex flex-wrap items-center gap-x-2">
                        <span className="font-semibold">{t(`action_${action.action?.toLowerCase()}`)}</span>
                        {action.step ? <span className="text-xs text-foreground-muted">{t("step")} {action.step}</span> : null}
                      </div>
                      <div className="text-xs text-foreground-muted">
                        {action.by ?? "—"} · <FormattedDateTime value={action.acted_at} />
                      </div>
                      {action.comment ? <p className="mt-1 text-xs italic text-foreground-muted">“{action.comment}”</p> : null}
                    </li>
                  ))}
                </ol>
              )}
            </CardBody>
          </Card>
        </div>
      </div>
    </>
  );
}
