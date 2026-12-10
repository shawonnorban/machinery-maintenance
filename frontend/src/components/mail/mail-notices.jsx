"use client";

import { useEffect } from "react";
import { usePathname } from "next/navigation";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { getEcho } from "@/lib/echo";

/**
 * Mail (AnnotechERP 40, step 3): "3 new mail in merchandising@…" anywhere in
 * the app, not only on the mail screen — from the person's own `user.{id}`
 * channel, one toast per sync, never one per mail. The mail screen shows its
 * own, so nothing here while it is open. Renders nothing; only people who
 * have a mailbox ever get the event.
 */
let meOnce = null; // asked once per tab, not on every page change

function whoAmI() {
  meOnce ??= fetch("/api/auth/me")
    .then((r) => (r.ok ? r.json() : null))
    .then((me) => me?.user?.id ?? me?.id ?? null)
    .catch(() => null);
  return meOnce;
}

function MailNotices() {
  const t = useT("mail");
  const toast = useToastManager();
  const pathname = usePathname();

  useEffect(() => {
    let channel = null;
    let alive = true;
    const onMail = pathname === "/mail";
    whoAmI()
      .then((id) => {
        const echo = getEcho();
        if (!alive || !id || !echo || onMail) return;
        channel = echo.private(`user.${id}`);
        channel.listen(".mail.event", (payload) => {
          if (payload.kind !== "new" || !payload.data?.count) return;
          toast.add({
            title: t("app.new_mail", { n: payload.data.count, email: payload.data.email }),
            description: [payload.data.from, payload.data.subject].filter(Boolean).join(" — "),
            type: "info",
          });
        });
      })
      .catch(() => {});
    return () => {
      alive = false;
      channel?.stopListening(".mail.event"); // the channel stays for the chat and the bell
    };
  }, [pathname, t, toast]);

  return null;
}

export { MailNotices };
