import { notFound } from "next/navigation";
import { getLocale } from "next-intl/server";
import { apiFetch } from "@/lib/api-server";
import { ErpPageHeader } from "@/components/layout/erp-page-header";
import { getT } from "@/lib/i18n-server";
import { screenContext } from "@/lib/navigation";
import { MailServers } from "@/components/mail/mail-servers";
import { MailMailboxes } from "@/components/mail/mail-mailboxes";
import { MailSyncMonitor } from "@/components/mail/mail-sync-monitor";

/**
 * Mail → Setup (AnnotechERP 40): Mail Servers and Mailboxes (step 1, admin
 * only — mail.accounts.manage) and the Sync Monitor (step 2, mail.monitor).
 */
export const dynamic = "force-dynamic";

const SCREENS = {
  servers: async () => <MailServers rows={await apiFetch("/erp/mail-servers")} />,
  mailboxes: async () => {
    const [rows, options] = await Promise.all([apiFetch("/erp/mail-mailboxes"), apiFetch("/mail/options")]);
    return <MailMailboxes rows={rows} servers={options.servers} users={options.users} />;
  },
  "sync-monitor": async () => {
    const data = await apiFetch("/mail/monitor");
    return <MailSyncMonitor rows={data.rows} totals={data.totals} />;
  },
};

export default async function MailSetupPage({ params }) {
  const { screen: key } = await params;
  const render = SCREENS[key];
  if (!render) notFound();

  const [t, locale, context] = await Promise.all([getT("mail"), getLocale(), screenContext(`/mail/${key}`)]);

  return (
    <>
      <ErpPageHeader
        context={context}
        title={context ? undefined : t(`screens.${key}`)}
        description={t(`descriptions.${key}`)}
        icon={context ? undefined : "Mail"}
        moduleCode="MAIL"
        locale={locale}
      />
      {await render()}
    </>
  );
}
