import { Inbox } from "lucide-react";
import { getLocale } from "next-intl/server";
import { apiFetch } from "@/lib/api-server";
import { ApiError } from "@/lib/api-error";
import { Card } from "@/components/ui/card";
import { EmptyState } from "@/components/ui/empty-state";
import { MailApp } from "@/components/mail/mail-app";
import { getT } from "@/lib/i18n-server";

/**
 * Mail (AnnotechERP 40, Norban's webmail, Outlook style). Step 3: the mail
 * screen itself — the person's own account, set by the admin (Mail → Mail
 * Accounts), its folders and levels, the list and the reading pane.
 */
export const dynamic = "force-dynamic";

/** The person's workspace, or null: no mail account set, so no Mail (the menu does not show it; this is a typed address). */
async function ownWorkspace() {
  try {
    return await apiFetch("/mail/workspace");
  } catch (error) {
    if (error instanceof ApiError && error.status === 403) return null;
    throw error;
  }
}

export default async function MailPage() {
  const [t, locale, workspace] = await Promise.all([getT("mail"), getLocale(), ownWorkspace()]);
  const list = workspace ? await apiFetch("/mail/messages") : null;

  // No breadcrumb or page title (user, 2026-12-21): the mail screen takes the whole page, as Outlook does.
  return !workspace ? (
    <Card>
      <EmptyState icon={<Inbox />} title={t("empty.title")} description={t("empty.text")} />
    </Card>
  ) : (
    <MailApp initial={workspace} initialList={list} locale={locale === "bn" ? "bn-BD" : "en-GB"} />
  );
}
