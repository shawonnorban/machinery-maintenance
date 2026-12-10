"use client";

import { useEffect, useState } from "react";
import { usePathname, useRouter } from "next/navigation";
import { BellRing } from "lucide-react";
import { useT } from "@/lib/i18n";

/**
 * Over a list opened from a notification (user, 2026-12-04): the list shows
 * only that notification's rows (the API's NoticeRows). Since 2026-12-08 the
 * address stays clean — proxy.js moves `?notice=<id>` into a short-lived
 * cookie for that page ("<path>|<id>") — so this strip reads the cookie, and
 * "Show all" clears it and reloads the page's data.
 */
const COOKIE = "notice_view";

function noticeFor(pathname) {
  const raw = document.cookie.split("; ").find((c) => c.startsWith(`${COOKIE}=`));
  if (!raw) return false;
  const [path] = decodeURIComponent(raw.slice(COOKIE.length + 1)).split("|");
  return path === pathname;
}

export function NoticeStrip() {
  const pathname = usePathname();
  const router = useRouter();
  const t = useT("notification");
  const [on, setOn] = useState(false);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setOn(noticeFor(pathname));
  }, [pathname]);
  if (!on) return null;
  const showAll = () => {
    document.cookie = `${COOKIE}=; path=/; max-age=0`;
    setOn(false);
    router.refresh();
  };

  return (
    <div className="mb-3 flex flex-wrap items-center gap-2 rounded-md border border-brand/30 bg-brand-subtle px-3 py-2 text-sm text-foreground">
      <BellRing className="size-4 shrink-0 text-brand" aria-hidden />
      <span className="font-medium">{t("notice_only")}</span>
      <button type="button" onClick={showAll} className="ml-auto font-semibold text-brand hover:underline">
        {t("notice_show_all")}
      </button>
    </div>
  );
}
