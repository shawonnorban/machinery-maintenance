"use client";

import { useEffect, useTransition } from "react";
import { History, RefreshCw } from "lucide-react";
import { useRouter } from "next/navigation";
import { RecordsGrid } from "@/components/erp/records-grid";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { syncMailbox } from "@/app/(app)/mail/[screen]/actions";

const SYNC_TONES = { IDLE: "success", QUEUED: "info", RUNNING: "info", ERROR: "danger", OFF: "muted" };

/**
 * Mail → Setup → Sync Monitor (AnnotechERP 40, step 2). Every mailbox's sync:
 * waiting, syncing, up to date or failed; the last and next run; how much of
 * the history window is in (older mail comes at night); attachments waiting
 * and kept; the last error. "Sync now" and "Bring older mail now" put a run on
 * the queue at once. While anything is waiting or syncing the page refreshes
 * itself every 10 seconds.
 *
 * @param {{ rows: object[], totals: object }} props
 */
function MailSyncMonitor({ rows, totals }) {
  const t = useT("mail");
  const toast = useToastManager();
  const router = useRouter();
  const [busy, startTransition] = useTransition();
  const live = rows.some((r) => r.sync_state === "QUEUED" || r.sync_state === "RUNNING");

  useEffect(() => {
    if (!live) return undefined;
    const timer = setInterval(() => router.refresh(), 10000);
    return () => clearInterval(timer);
  }, [live, router]);

  const shown = rows.map((r) => ({
    ...r,
    mails: r.window_messages > 0 ? `${r.local_messages} / ${r.window_messages}` : String(r.local_messages),
    history: r.folders === 0 ? "—" : `${r.progress}%`,
  }));

  const columns = [
    { key: "email", label: t("f.email"), type: "mono" },
    { key: "user_name", label: t("f.person") },
    { key: "sync_state", label: t("monitor.state"), type: "badge", labels: Object.fromEntries(Object.keys(SYNC_TONES).map((k) => [k, t(`sync.${k}`)])), tones: SYNC_TONES },
    { key: "last_sync_at", label: t("monitor.last"), type: "datetime" },
    { key: "mails", label: t("monitor.mails"), align: "right" },
    { key: "history", label: t("monitor.history"), align: "right" },
    { key: "attachments_queued", label: t("monitor.queued"), type: "number" },
  ];
  // Kept narrow so both row buttons stay in view; the rest is under View.
  const viewFields = [
    ...columns,
    { key: "next_sync_at", label: t("monitor.next"), type: "datetime" },
    { key: "unread", label: t("monitor.unread"), type: "number" },
    { key: "display_name", label: t("f.display_name") },
    { key: "server", label: t("f.server") },
    { key: "last_sync_new", label: t("monitor.new"), type: "number" },
    { key: "last_sync_ms", label: t("monitor.took"), type: "number" },
    { key: "stored_mb", label: t("monitor.stored"), type: "number" },
    { key: "sync_error", label: t("monitor.error"), span: 2 },
  ];

  function run(row, backfill) {
    startTransition(async () => {
      const res = await syncMailbox(row.id, backfill);
      if (res.status !== "ok") {
        toast.add({ title: Object.values(res.errors ?? {})[0]?.[0] ?? res.message, type: "danger" });
        return;
      }
      toast.add({ title: t("monitor.queued_toast", { email: row.email }), type: "success" });
      router.refresh();
    });
  }

  return (
    <div className="flex flex-col gap-3">
      <p className="text-sm text-foreground-muted">
        {t("monitor.totals", { mailboxes: totals.mailboxes, syncing: totals.syncing, errors: totals.errors, messages: totals.messages, stored: totals.stored_mb, open: totals.backfill_open })}
        <br />
        {totals.storage?.limit_mb
          ? t("monitor.storage", { used: (totals.storage.used_mb / 1024).toFixed(1), limit: (totals.storage.limit_mb / 1024).toFixed(1) })
          : t("monitor.storage_none", { used: ((totals.storage?.used_mb ?? 0) / 1024).toFixed(1) })}
        <br />
        {t("monitor.night")}
      </p>
      {totals.storage?.full ? <p className="rounded-md bg-warning-subtle px-3 py-2 text-sm text-foreground">{t("monitor.storage_full")}</p> : null}
      <RecordsGrid
        exportName="mail-sync-monitor"
        rows={shown}
        header={{ title: t("monitor.title", { count: rows.length }), searchLabel: t("filters") }}
        emptyText={t("monitor.empty")}
        columns={columns}
        view={{ label: t("view"), title: t("screens.sync-monitor"), titleKey: "email", fields: viewFields }}
        rowActions={[
          { key: "sync", label: t("monitor.sync_now"), icon: <RefreshCw className="size-4" />, onClick: (r) => run(r, false), disabled: (r) => busy || r.sync_state === "OFF" },
          { key: "older", label: t("monitor.older_now"), icon: <History className="size-4" />, onClick: (r) => run(r, true), disabled: (r) => busy || r.sync_state === "OFF" || r.backfill_done },
        ]}
      />
    </div>
  );
}

export { MailSyncMonitor };
