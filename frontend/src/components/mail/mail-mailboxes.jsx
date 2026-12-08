"use client";

import { useState, useTransition } from "react";
import { KeyRound, ListPlus, Users, X } from "lucide-react";
import { useRouter } from "next/navigation";
import { RecordsGrid } from "@/components/erp/records-grid";
import { DialogFormButton } from "@/components/erp/dialog-form-button";
import { MultiPick } from "@/components/erp/multi-pick";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Checkbox } from "@/components/ui/checkbox";
import { Select } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { createResource, updateResource, testMailbox, saveMailboxUsers, addManyMailboxes } from "@/app/(app)/mail/[screen]/actions";

const RESOURCE = "mail-mailboxes";
const BOOLEANS = ["sync_enabled", "active"];
const STATUS_TONES = { NEW: "muted", OK: "success", LOGIN: "danger", CERTIFICATE: "warning", UNREACHABLE: "danger" };

const firstError = (result) => Object.values(result.errors ?? {})[0]?.[0] ?? result.message;

/**
 * Mail → Setup → Mailboxes (AnnotechERP 40, step 1). Each address on the
 * company's server: added one at a time or many at once (Norban has 300+,
 * pasted from Excel, each optionally given to the person with the same
 * sign-in address), tested by logging in through the master user, and given
 * to the people who use it — with or without sending.
 *
 * @param {{ rows: object[], servers: object[], users: object[] }} props
 */
function MailMailboxes({ rows, servers, users }) {
  const t = useT("mail");
  const toast = useToastManager();
  const router = useRouter();
  const [busy, startTransition] = useTransition();
  const [people, setPeople] = useState(null); // { mailbox, list: [{ user_id, can_send }] }
  const [tested, setTested] = useState(null); // { mailbox, result }
  const [bulk, setBulk] = useState(null); // { server, lines, assign, outcome }

  const serverOptions = servers.filter((s) => s.active).map((s) => ({ value: s.id, label: s.name }));
  const userOptions = users.map((u) => ({ value: u.id, label: `${u.name} (${u.email})` }));
  const userName = Object.fromEntries(users.map((u) => [u.id, `${u.name} (${u.email})`]));

  const fields = [
    { name: "mail_host_id", label: t("f.server"), type: "select", required: true, options: serverOptions, default: serverOptions.length === 1 ? serverOptions[0].value : undefined },
    { name: "email", label: t("f.email"), type: "email", required: true, placeholder: "shawon.mis@norbangroup.com" },
    { name: "display_name", label: t("f.display_name") },
    { name: "login", label: t("f.login"), help: t("hint.login") },
    { name: "password", label: t("f.password"), type: "password", help: t("hint.password") },
    { name: "history_months", label: t("f.history_months"), type: "number", default: 12, help: t("hint.history_months") },
    { name: "auto_download_mb", label: t("f.auto_download_mb"), type: "number", default: 10, help: t("hint.auto_download_mb") },
    { name: "remarks", label: t("f.remarks"), type: "textarea" },
    { name: "sync_enabled", label: t("f.sync_enabled"), type: "checkbox", default: true },
    { name: "active", label: t("f.active"), type: "checkbox", default: true },
  ];
  const statusLabels = Object.fromEntries(Object.keys(STATUS_TONES).map((k) => [k, t(`status.${k}`)]));
  // Kept narrow so the row buttons stay in view; the server, login and last test are under View.
  const columns = [
    { key: "email", label: t("f.email"), type: "mono" },
    { key: "display_name", label: t("f.display_name") },
    { key: "user_names", label: t("f.people") },
    { key: "status", label: t("f.status"), type: "badge", labels: statusLabels, tones: STATUS_TONES },
    { key: "inbox_messages", label: t("f.inbox_messages"), type: "number" },
    { key: "active", label: t("f.active"), type: "status" },
  ];
  const viewFields = [
    ...columns,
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

  function savePeople() {
    startTransition(async () => {
      const res = await saveMailboxUsers(people.mailbox.id, people.list);
      if (res.status !== "ok") {
        toast.add({ title: firstError(res), type: "danger" });
        return;
      }
      toast.add({ title: t("mailbox.saved"), type: "success" });
      setPeople(null);
      router.refresh();
    });
  }

  function addMany() {
    startTransition(async () => {
      const res = await addManyMailboxes({ mail_host_id: bulk.server, lines: bulk.lines, assign_same_email: bulk.assign });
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
        rows={rows}
        header={{
          title: t("mailbox.title", { count: rows.length }),
          searchLabel: t("filters"),
          action: (
            <div className="flex flex-wrap gap-2">
              <Button variant="outline" onClick={() => setBulk({ server: serverOptions[0]?.value ?? "", lines: "", assign: true, outcome: null })} disabled={!serverOptions.length}>
                <ListPlus /> {t("mailbox.bulk")}
              </Button>
              <DialogFormButton variant="primary" label={t("mailbox.new")} title={t("mailbox.new")} fields={fields} action={createResource.bind(null, RESOURCE, BOOLEANS)} submitLabel={t("save")} />
            </div>
          ),
        }}
        emptyText={t("mailbox.empty")}
        columns={columns}
        view={{ label: t("view"), title: t("screens.mailboxes"), titleKey: "email", fields: viewFields }}
        edit={{ fields, columns: 2, action: updateResource.bind(null, RESOURCE, BOOLEANS), title: t("mailbox.edit"), submitLabel: t("save") }}
        rowActions={[
          { key: "people", label: t("mailbox.people"), icon: <Users className="size-4" />, onClick: (r) => setPeople({ mailbox: r, list: r.users.map((u) => ({ user_id: u.id, can_send: u.can_send })) }) },
          { key: "test", label: t("mailbox.test"), icon: <KeyRound className="size-4" />, onClick: (r) => test(r) },
        ]}
      />

      {people ? (
        <Modal open onOpenChange={(next) => !next && setPeople(null)} title={t("mailbox.people_title", { email: people.mailbox.email })} description={t("mailbox.people_hint")} className="max-w-2xl">
          <div className="flex flex-col gap-3">
            <MultiPick
              ariaLabel={t("mailbox.people_pick")}
              placeholder={t("mailbox.people_pick")}
              options={userOptions}
              value={people.list.map((p) => p.user_id)}
              onChange={(ids) => setPeople({ ...people, list: ids.map((id) => people.list.find((p) => p.user_id === id) ?? { user_id: id, can_send: true }) })}
            />
            {people.list.length === 0 ? <p className="text-sm text-foreground-muted">{t("mailbox.nobody")}</p> : null}
            <ul className="flex flex-col divide-y divide-border rounded-md border border-border">
              {people.list.map((p) => (
                <li key={p.user_id} className="flex items-center gap-3 px-3 py-2 text-sm">
                  <span className="min-w-0 flex-1 truncate">{userName[p.user_id] ?? p.user_id}</span>
                  <label className="flex items-center gap-2">
                    <Checkbox checked={p.can_send} onCheckedChange={(v) => setPeople({ ...people, list: people.list.map((x) => (x.user_id === p.user_id ? { ...x, can_send: Boolean(v) } : x)) })} />
                    {t("mailbox.can_send")}
                  </label>
                  <Button variant="ghost" size="sm" aria-label={t("mailbox.remove")} onClick={() => setPeople({ ...people, list: people.list.filter((x) => x.user_id !== p.user_id) })}>
                    <X />
                  </Button>
                </li>
              ))}
            </ul>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setPeople(null)}>
                {t("cancel")}
              </Button>
              <Button onClick={savePeople} disabled={busy}>
                {t("save")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}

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
              <Textarea rows={10} value={bulk.lines} onChange={(e) => setBulk({ ...bulk, lines: e.target.value })} placeholder={"shawon.mis@norbangroup.com, Shawon (MIS)\nmerchandising@norbangroup.com, Merchandising"} className="font-mono" />
            </label>
            <label className="flex items-center gap-2">
              <Checkbox checked={bulk.assign} onCheckedChange={(v) => setBulk({ ...bulk, assign: Boolean(v) })} />
              {t("mailbox.bulk_assign")}
            </label>
            {bulk.outcome ? (
              <div className="flex flex-col gap-2 rounded-md border border-border p-3">
                <p className="font-semibold text-success">{t("mailbox.bulk_done", { n: bulk.outcome.created.length })}</p>
                {bulk.outcome.created.some((c) => c.assigned) ? (
                  <p className="text-foreground-muted">
                    {bulk.outcome.created.filter((c) => c.assigned).length} {t("mailbox.bulk_assigned")}
                  </p>
                ) : null}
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
