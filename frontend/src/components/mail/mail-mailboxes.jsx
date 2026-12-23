"use client";

import { useState, useTransition } from "react";
import { KeyRound, ListPlus } from "lucide-react";
import { useRouter } from "next/navigation";
import { RecordsGrid } from "@/components/erp/records-grid";
import { DialogFormButton } from "@/components/erp/dialog-form-button";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Select } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { createResource, updateResource, testMailbox, addManyMailboxes } from "@/app/(app)/mail/[screen]/actions";

const RESOURCE = "mail-mailboxes";
const BOOLEANS = ["sync_enabled", "active"];
const STATUS_TONES = { NEW: "muted", OK: "success", LOGIN: "danger", CERTIFICATE: "warning", UNREACHABLE: "danger" };

const firstError = (result) => Object.values(result.errors ?? {})[0]?.[0] ?? result.message;

/** Outlook's "User Name" for an address: what comes before @ (shawon.mis for shawon.mis@norbangroup.com). */
const userName = (email) => String(email ?? "").split("@")[0].trim();

/**
 * Mail → Setup → Mail Accounts (AnnotechERP 40; the user, 2026-12-20). The
 * admin sets each person's own mail account — one a person — one at a time or
 * many at once (Norban has 300+, pasted from Excel), and tests its login.
 * With it the person sees the Mail module; without it they do not.
 *
 * @param {{ rows: object[], servers: object[], users: object[] }} props
 */
function MailMailboxes({ rows, servers, users }) {
  const t = useT("mail");
  const toast = useToastManager();
  const router = useRouter();
  const [busy, startTransition] = useTransition();
  const [tested, setTested] = useState(null); // { mailbox, result }
  const [bulk, setBulk] = useState(null); // { server, lines, outcome }

  const serverOptions = servers.filter((s) => s.active).map((s) => ({ value: s.id, label: s.name }));
  // One account a person: a new one is for somebody without; an edit may also keep its own person.
  const userOptions = (accountId) => users.filter((u) => !u.account_id || u.account_id === accountId).map((u) => ({ value: u.id, label: `${u.name} (${u.email})` }));
  const covered = users.filter((u) => u.account_id).length;

  const fieldsFor = (accountId) => [
    { name: "user_id", label: t("f.person"), type: "select", required: true, options: userOptions(accountId), help: t("hint.person") },
    { name: "mail_host_id", label: t("f.server"), type: "select", required: true, options: serverOptions, default: serverOptions.length === 1 ? serverOptions[0].value : undefined },
    {
      name: "email",
      label: t("f.email"),
      type: "email",
      required: true,
      placeholder: "shawon.mis@norbangroup.com",
      // As Outlook fills "User Name": the part before @ follows the address, unless something else was written there.
      sets: (value, values) => (!values.login || values.login === userName(values.email) || values.login === values.email ? { login: userName(value) } : {}),
    },
    { name: "display_name", label: t("f.display_name"), help: t("hint.display_name") },
    { name: "login", label: t("f.login"), help: t("hint.login"), placeholderFrom: (values) => userName(values.email) },
    { name: "password", label: t("f.password"), type: "password", help: t("hint.password") },
    { name: "history_months", label: t("f.history_months"), type: "number", default: 12, help: t("hint.history_months") },
    { name: "auto_download_mb", label: t("f.auto_download_mb"), type: "number", default: 10, help: t("hint.auto_download_mb") },
    { name: "remarks", label: t("f.remarks"), type: "textarea" },
    { name: "sync_enabled", label: t("f.sync_enabled"), type: "checkbox", default: true },
    { name: "active", label: t("f.active"), type: "checkbox", default: true, help: t("hint.active") },
  ];
  const statusLabels = Object.fromEntries(Object.keys(STATUS_TONES).map((k) => [k, t(`status.${k}`)]));
  // Kept narrow so the row buttons stay in view; the server, login and last test are under View.
  const columns = [
    { key: "person", label: t("f.person") },
    { key: "email", label: t("f.email"), type: "mono" },
    { key: "status", label: t("f.status"), type: "badge", labels: statusLabels, tones: STATUS_TONES },
    { key: "inbox_messages", label: t("f.inbox_messages"), type: "number" },
    { key: "active", label: t("f.active"), type: "status" },
  ];
  const viewFields = [
    ...columns,
    { key: "user_email", label: t("f.person_email"), type: "mono" },
    { key: "display_name", label: t("f.display_name") },
    { key: "server", label: t("f.server") },
    { key: "login", label: t("f.login"), type: "mono" },
    { key: "tested_at", label: t("f.tested_at"), type: "datetime" },
    { key: "last_error", label: t("f.last_error"), span: 2 },
    { key: "history_months", label: t("f.history_months"), type: "number" },
    { key: "auto_download_mb", label: t("f.auto_download_mb"), type: "number" },
    { key: "sync_enabled", label: t("f.sync_enabled"), type: "yesno" },
    { key: "remarks", label: t("f.remarks"), span: 2 },
  ];

  function test(mailbox) {
    setTested({ mailbox, result: null });
    startTransition(async () => {
      const res = await testMailbox(mailbox.id);
      if (res.status !== "ok") {
        toast.add({ title: firstError(res), type: "danger" });
        setTested(null);
        return;
      }
      setTested({ mailbox, result: res.data.result });
      router.refresh();
    });
  }

  function addMany() {
    startTransition(async () => {
      const res = await addManyMailboxes({ mail_host_id: bulk.server, lines: bulk.lines });
      if (res.status !== "ok") {
        toast.add({ title: firstError(res), type: "danger" });
        return;
      }
      toast.add({ title: t("mailbox.bulk_done", { n: res.data.created.length }), type: "success" });
      setBulk({ ...bulk, outcome: res.data });
      router.refresh();
    });
  }

  return (
    <>
      <RecordsGrid
        exportName="mail-mailboxes"
        rows={rows.map((r) => ({ ...r, person: r.user_name ?? t("mailbox.no_person"), own_fields: fieldsFor(r.id) }))}
        header={{
          title: t("mailbox.title", { count: rows.length }),
          searchLabel: t("filters"),
          action: (
            <div className="flex flex-wrap items-center gap-2">
              <span className="text-sm text-foreground-muted">{t("mailbox.coverage", { with: covered, all: users.length })}</span>
              <Button variant="outline" onClick={() => setBulk({ server: serverOptions[0]?.value ?? "", lines: "", outcome: null })} disabled={!serverOptions.length}>
                <ListPlus /> {t("mailbox.bulk")}
              </Button>
              <DialogFormButton variant="primary" label={t("mailbox.new")} title={t("mailbox.new")} fields={fieldsFor(null)} action={createResource.bind(null, RESOURCE, BOOLEANS)} submitLabel={t("save")} />
            </div>
          ),
        }}
        emptyText={t("mailbox.empty")}
        columns={columns}
        view={{ label: t("view"), title: t("screens.mailboxes"), titleKey: "person", fields: viewFields }}
        edit={{ rowFields: "own_fields", columns: 2, action: updateResource.bind(null, RESOURCE, BOOLEANS), title: t("mailbox.edit"), submitLabel: t("save") }}
        rowActions={[
          { key: "test", label: t("mailbox.test"), icon: <KeyRound className="size-4" />, onClick: (r) => test(r) },
        ]}
      />

      {tested ? (
        <Modal open onOpenChange={(next) => !next && setTested(null)} title={t("mailbox.test_title", { email: tested.mailbox.email })} className="max-w-2xl">
          {!tested.result ? (
            <p className="py-6 text-center text-sm text-foreground-muted">{t("mailbox.testing")}</p>
          ) : (
            <div className="flex flex-col gap-3 text-sm">
              <div className="flex items-center gap-2">
                <Badge variant={tested.result.status === "OK" ? "success" : "danger"}>{statusLabels[tested.result.status] ?? tested.result.status}</Badge>
                {tested.result.status === "OK" ? (
                  <span>{t("mailbox.test_ok", { n: tested.result.inbox?.messages ?? 0, unseen: tested.result.inbox?.unseen ?? 0 })}</span>
                ) : (
                  <span>{t("mailbox.test_failed")}</span>
                )}
              </div>
              {tested.result.error ? <p className="rounded-md bg-danger-subtle p-2 break-words text-danger">{tested.result.error}</p> : null}
              {tested.result.folders.length ? (
                <div>
                  <p className="mb-1 font-semibold">{t("mailbox.folders")}</p>
                  <div className="flex flex-wrap gap-1.5">
                    {tested.result.folders.map((f) => (
                      <Badge key={f.path} variant={f.kind === "other" ? "neutral" : "brand"}>
                        {f.name}
                      </Badge>
                    ))}
                  </div>
                </div>
              ) : null}
              {tested.result.capabilities.length ? (
                <div>
                  <p className="mb-1 font-semibold">{t("mailbox.capabilities")}</p>
                  <p className="font-mono text-xs break-words text-foreground-muted">{tested.result.capabilities.join(" ")}</p>
                </div>
              ) : null}
              <div className="flex justify-end">
                <Button variant="outline" onClick={() => setTested(null)}>
                  {t("close")}
                </Button>
              </div>
            </div>
          )}
        </Modal>
      ) : null}

      {bulk ? (
        <Modal open onOpenChange={(next) => !next && setBulk(null)} title={t("mailbox.bulk_title")} description={t("mailbox.bulk_hint")} className="max-w-2xl">
          <div className="flex flex-col gap-3 text-sm">
            <label className="flex flex-col gap-1.5 font-semibold">
              {t("f.server")} *
              <Select value={bulk.server} onValueChange={(v) => setBulk({ ...bulk, server: v })} options={serverOptions} />
            </label>
            <label className="flex flex-col gap-1.5 font-semibold">
              {t("mailbox.bulk_lines")} *
              <Textarea rows={10} value={bulk.lines} onChange={(e) => setBulk({ ...bulk, lines: e.target.value })} placeholder={"shawon.mis@norbangroup.com, shawon@norban.erp\nrafiq@norbangroup.com, EMP-0214\nnadia@norbangroup.com"} className="font-mono" />
            </label>
            {bulk.outcome ? (
              <div className="flex flex-col gap-2 rounded-md border border-border p-3">
                <p className="font-semibold text-success">{t("mailbox.bulk_done", { n: bulk.outcome.created.length })}</p>
                {bulk.outcome.skipped.length ? (
                  <>
                    <p className="font-semibold text-warning">{t("mailbox.bulk_skipped")}</p>
                    <ul className="max-h-40 overflow-y-auto text-foreground-muted">
                      {bulk.outcome.skipped.map((s) => (
                        <li key={s.line}>
                          {s.line}: {s.text} — {t(`mailbox.skip.${s.reason}`)}
                        </li>
                      ))}
                    </ul>
                  </>
                ) : null}
              </div>
            ) : null}
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setBulk(null)}>
                {t("close")}
              </Button>
              <Button onClick={addMany} disabled={busy || !bulk.server || !bulk.lines.trim()}>
                <ListPlus /> {t("mailbox.bulk_add")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}
    </>
  );
}

export { MailMailboxes };
