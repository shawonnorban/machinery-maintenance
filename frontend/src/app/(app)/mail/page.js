import { Inbox } from "lucide-react";
import { getLocale } from "next-intl/server";
import { apiFetch } from "@/lib/api-server";
import { ErpPageHeader } from "@/components/layout/erp-page-header";
import { Card } from "@/components/ui/card";
import { EmptyState } from "@/components/ui/empty-state";
import { MailApp } from "@/components/mail/mail-app";
import { getT } from "@/lib/i18n-server";
import { screenContext } from "@/lib/navigation";

/**
 * Mail (AnnotechERP 40, Norban's webmail, Outlook style). Step 3: the mail
 * screen itself — the person's mailboxes (Mailboxes → People) and levels, the
 * list and the reading pane; or, with no mailbox given yet, what is missing.
 */
export const dynamic = "force-dynamic";

export default async function MailPage() {
  const [t, locale, context, workspace] = await Promise.all([getT("mail"), getLocale(), screenContext("/mail"), apiFetch("/mail/workspace")]);
  const list = workspace.mailboxes.length ? await apiFetch("/mail/messages") : { rows: [], cursor: null };

  return (
    <>
      <ErpPageHeader
        context={context}
        title={context ? undefined : t("screens.inbox")}
        icon={context ? undefined : "Mail"}
        moduleCode="MAIL"
        locale={locale}
      />
      {workspace.mailboxes.length === 0 ? (
        <Card>
          <EmptyState icon={<Inbox />} title={t("empty.title")} description={t("empty.text")} />
        </Card>
      ) : (
        <MailApp initial={workspace} initialList={list} locale={locale === "bn" ? "bn-BD" : "en-GB"} />
      )}
    </>
  );
}
