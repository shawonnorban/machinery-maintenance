"use client";

import { useState, useTransition } from "react";
import { PlugZap, ShieldCheck, TriangleAlert } from "lucide-react";
import { useRouter } from "next/navigation";
import { RecordsGrid } from "@/components/erp/records-grid";
import { DialogFormButton } from "@/components/erp/dialog-form-button";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { dateTime12 } from "@/lib/clock";
import { createResource, updateResource, probeServer, trustServer } from "@/app/(app)/mail/[screen]/actions";

const RESOURCE = "mail-servers";
const BOOLEANS = ["active", "footer_enabled"];
const CERT_TONES = { APPROVED: "success", TRUSTED: "success", PENDING: "warning", UNKNOWN: "muted", PLAIN: "warning" };

/** Outlook's "Use Defaults": the port that goes with the account type and security picked. */
const INCOMING_PORTS = { pop3: { none: 110, starttls: 110, ssl: 995 }, imap: { none: 143, starttls: 143, ssl: 993 } };
const OUTGOING_PORTS = { none: 25, starttls: 587, ssl: 465 };

/** "0c07d89e…" → "0C:07:D8:9E:…", the way `openssl x509 -fingerprint` prints it, to read out loud and compare. */
const colons = (hex) => (hex ?? "").toUpperCase().match(/.{1,2}/g)?.join(":") ?? "";

/**
 * Mail → Setup → Mail Servers (AnnotechERP 40, step 1). The company's server
 * with its master user; Test connection looks at both ends without logging
 * in and lets the admin approve a certificate the system does not already
 * trust (Norban's is Dovecot's self-signed default) — only the one the server
 * itself showed, by its fingerprint.
 *
 * @param {{ rows: object[] }} props
 */
function MailServers({ rows }) {
  const t = useT("mail");
  const toast = useToastManager();
  const router = useRouter();
  const [testing, setTesting] = useState(null); // { server, result }
  const [busy, startTransition] = useTransition();

  // Outlook's order and words: "None" first, as Norban's Outlook has it (user, 2026-12-23).
  const enc = ["none", "ssl", "starttls"].map((v) => ({ value: v, label: t(`enc.${v}`) }));
  const fields = [
    { name: "name", label: t("f.name"), required: true, placeholder: "Norban Mail" },
    {
      name: "incoming_protocol",
      label: t("f.incoming_protocol"),
      type: "select",
      required: true,
      default: "pop3",
      options: ["pop3", "imap"].map((v) => ({ value: v, label: t(`proto.${v}`) })),
      helpWhen: { pop3: t("hint.proto_pop3"), imap: t("hint.proto_imap") },
      sets: (value, values) => ({ imap_port: INCOMING_PORTS[value]?.[values.imap_encryption] ?? values.imap_port }),
    },
    { name: "imap_host", label: t("f.imap_host"), required: true, placeholder: "mail.norbangroup.com", help: t("hint.imap_host") },
    { name: "smtp_host", label: t("f.smtp_host"), required: true, placeholder: "mail.norbangroup.com" },
    { name: "imap_port", label: t("f.imap_port"), type: "number", required: true, default: 110, help: t("hint.imap_port") },
    { name: "smtp_port", label: t("f.smtp_port"), type: "number", required: true, default: 25, help: t("hint.smtp_port") },
    {
      name: "imap_encryption",
      label: t("f.imap_encryption"),
      type: "select",
      required: true,
      default: "none",
      options: enc,
      warnWhen: { none: t("hint.enc_none") },
      sets: (value, values) => ({ imap_port: INCOMING_PORTS[values.incoming_protocol]?.[value] ?? values.imap_port }),
    },
    {
      name: "smtp_encryption",
      label: t("f.smtp_encryption"),
      type: "select",
      required: true,
      default: "none",
      options: enc,
      warnWhen: { none: t("hint.enc_none_smtp") },
      sets: (value, values) => ({ smtp_port: OUTGOING_PORTS[value] ?? values.smtp_port }),
    },
    { name: "auth_mode", label: t("f.auth_mode"), type: "select", required: true, default: "MASTER", options: ["MASTER", "MAILBOX"].map((v) => ({ value: v, label: t(`auth.${v}`) })) },
    { name: "master_user", label: t("f.master_user"), help: t("hint.master_user"), showWhen: { field: "auth_mode", value: "MASTER" } },
    { name: "master_password", label: t("f.master_password"), type: "password", help: t("hint.master_password"), showWhen: { field: "auth_mode", value: "MASTER" } },
    { name: "master_separator", label: t("f.master_separator"), default: "*", help: t("hint.master_separator"), showWhen: { field: "auth_mode", value: "MASTER" } },
    { name: "footer_text", label: t("f.footer_text"), help: t("hint.footer_text") },
    { name: "link_over_mb", label: t("f.link_over_mb"), type: "number", default: 20, help: t("hint.link_over_mb") },
    { name: "keep_mode", label: t("f.keep_mode"), type: "select", default: "LIST", options: ["LIST", "ALL"].map((k) => ({ value: k, label: t(`keep.${k}`) })), help: t("hint.keep_mode") },
    { name: "remarks", label: t("f.remarks"), type: "textarea" },
    { name: "footer_enabled", label: t("f.footer_enabled"), type: "checkbox", default: true },
    { name: "active", label: t("f.active"), type: "checkbox", default: true },
  ];
  const columns = [
    { key: "name", label: t("f.name") },
    { key: "imap", label: t("f.imap"), type: "mono" },
    { key: "smtp", label: t("f.smtp"), type: "mono" },
    { key: "auth", label: t("f.auth_mode") },
    { key: "certificate_state", label: t("f.certificate"), type: "badge", labels: Object.fromEntries(Object.keys(CERT_TONES).map((k) => [k, t(`cert.${k}`)])), tones: CERT_TONES },
    { key: "mailboxes", label: t("f.mailboxes"), type: "number" },
    { key: "active", label: t("f.status"), type: "status" },
  ];
  const shown = rows.map((r) => ({
    ...r,
    imap: `${(r.incoming_protocol ?? "imap").toUpperCase()} ${r.imap_host}:${r.imap_port} ${t(`enc_short.${r.imap_encryption}`)}`,
    smtp: `SMTP ${r.smtp_host}:${r.smtp_port} ${t(`enc_short.${r.smtp_encryption}`)}`,
    auth: r.auth_mode === "MASTER" ? `${t("f.master_user")}: ${r.master_user ?? ""}` : t("auth.MAILBOX"),
  }));

  function test(server) {
    setTesting({ server, result: null });
    startTransition(async () => {
      const result = await probeServer(server.id);
      if (result.status !== "ok") {
        toast.add({ title: Object.values(result.errors ?? {})[0]?.[0] ?? result.message, type: "danger" });
        setTesting(null);
        return;
      }
      setTesting({ server: result.data.server, result: result.data });
      router.refresh();
    });
  }

  function approve() {
    const { result, server } = testing;
    const pins = {};
    if (result.imap.certificate && !result.imap.certificate.trusted) pins.imap_fingerprint = result.imap.certificate.fingerprint;
    if (result.smtp.certificate && !result.smtp.certificate.trusted) pins.smtp_fingerprint = result.smtp.certificate.fingerprint;
    startTransition(async () => {
      const res = await trustServer(server.id, pins);
      if (res.status !== "ok") {
        toast.add({ title: Object.values(res.errors ?? {})[0]?.[0] ?? res.message, type: "danger" });
        return;
      }
      toast.add({ title: t("server.approved_done"), type: "success" });
      setTesting({ server: res.data, result });
      router.refresh();
    });
  }

  const needsApproval =
    testing?.result &&
    ["imap", "smtp"].some((end) => {
      const cert = testing.result[end].certificate;
      return cert && !cert.trusted && testing.server[`${end}_fingerprint`] !== cert.fingerprint;
    });

  return (
    <>
      <RecordsGrid
        exportName="mail-servers"
        rows={shown}
        header={{
          title: t("server.title", { count: rows.length }),
          searchLabel: t("filters"),
          action: <DialogFormButton variant="primary" label={t("server.new")} title={t("server.new")} fields={fields} action={createResource.bind(null, RESOURCE, BOOLEANS)} submitLabel={t("save")} />,
        }}
        emptyText={t("server.empty")}
        columns={columns}
        edit={{ fields, columns: 2, action: updateResource.bind(null, RESOURCE, BOOLEANS), title: t("server.edit"), submitLabel: t("save") }}
        rowActions={[{ key: "test", label: t("server.test"), icon: <PlugZap className="size-4" />, onClick: (r) => test(r) }]}
      />
      {testing ? (
        <Modal open onOpenChange={(next) => !next && setTesting(null)} title={t("server.test_title", { name: testing.server.name })} description={t("server.test_hint")} className="max-w-3xl">
          {!testing.result ? (
            <p className="py-6 text-center text-sm text-foreground-muted">{t("server.testing")}</p>
          ) : (
            <div className="flex flex-col gap-4">
              <div className="grid gap-4 md:grid-cols-2">
                <EndCard t={t} title={t(`f.incoming_${testing.server.incoming_protocol ?? "imap"}`)} end={testing.result.imap} pinned={testing.server.imap_fingerprint} />
                <EndCard t={t} title={t("f.smtp")} end={testing.result.smtp} pinned={testing.server.smtp_fingerprint} smtp />
              </div>
              {needsApproval ? (
                <div className="flex flex-col gap-3 rounded-md border border-warning/30 bg-warning-subtle p-3 text-sm">
                  <p className="flex gap-2 text-foreground">
                    <TriangleAlert className="mt-0.5 size-4 shrink-0 text-warning" />
                    {t("server.approve_warn")}
                  </p>
                  <div className="flex justify-end">
                    <Button onClick={approve} disabled={busy}>
                      <ShieldCheck /> {t("server.approve")}
                    </Button>
                  </div>
                </div>
              ) : null}
              <div className="flex justify-end">
                <Button variant="outline" onClick={() => setTesting(null)}>
                  {t("close")}
                </Button>
              </div>
            </div>
          )}
        </Modal>
      ) : null}
    </>
  );
}

/** One end of the server as the probe saw it: reachable or not, its certificate, and for SMTP the size limit and login methods. */
function EndCard({ t, title, end, pinned, smtp = false }) {
  const cert = end.certificate;
  const approved = cert && pinned && pinned === cert.fingerprint;
  return (
    <section className="flex flex-col gap-2 rounded-md border border-border p-3 text-sm">
      <h3 className="font-semibold text-foreground">{title}</h3>
      {end.error && !cert ? <p className="text-danger">{t("server.unreachable", { error: end.error })}</p> : null}
      {end.plain && !end.error ? (
        <>
          <p className="text-success">{t("server.plain_ok", { greeting: end.greeting ?? "" })}</p>
          {smtp ? <p className="text-foreground-muted">{t("server.auth_methods")}: {end.auth?.length ? end.auth.join(", ") : t("server.plain_no_auth")}</p> : null}
          <p className="rounded-md bg-warning-subtle p-2 text-foreground">{t("server.plain_warn")}</p>
        </>
      ) : null}
      {cert ? (
        <dl className="grid grid-cols-[8rem_minmax(0,1fr)] gap-x-3 gap-y-1">
          <dt className="text-foreground-muted">{t("server.subject")}</dt>
          <dd className="break-all">{cert.subject}</dd>
          <dt className="text-foreground-muted">{t("server.issuer")}</dt>
          <dd className="break-all">{cert.issuer}</dd>
          <dt className="text-foreground-muted">{t("server.valid_to")}</dt>
          <dd className="flex flex-wrap items-center gap-1.5">
            {dateTime12(cert.valid_to)}
            {cert.expired ? <Badge variant="danger">{t("server.expired")}</Badge> : null}
            {cert.self_signed ? <Badge variant="warning">{t("server.self_signed")}</Badge> : null}
          </dd>
          <dt className="text-foreground-muted">{t("server.fingerprint")}</dt>
          <dd className="font-mono text-xs break-all">{colons(cert.fingerprint)}</dd>
          {smtp ? (
            <>
              <dt className="text-foreground-muted">{t("f.size_limit")}</dt>
              <dd>{end.size ? t("server.size", { mb: Math.round(end.size / 1048576) }) : "—"}</dd>
              <dt className="text-foreground-muted">{t("server.auth_methods")}</dt>
              <dd>{end.auth?.length ? end.auth.join(", ") : "—"}</dd>
            </>
          ) : null}
        </dl>
      ) : null}
      {smtp && cert && !end.auth?.length ? <p className="rounded-md bg-warning-subtle p-2 text-foreground">{t("server.no_smtp_auth")}</p> : null}
      {cert ? (
        <p className={cert.trusted || approved ? "text-success" : "text-warning"}>
          {cert.trusted ? t("server.trusted_yes") : approved ? t("server.approved") : t("server.trusted_no")}
        </p>
      ) : null}
    </section>
  );
}

export { MailServers };
