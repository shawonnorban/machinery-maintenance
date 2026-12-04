"use client";

import Link from "next/link";
import { usePathname, useSearchParams } from "next/navigation";
import { BellRing } from "lucide-react";
import { useT } from "@/lib/i18n";

/**
 * Over a list opened from a notification (user, 2026-12-04): the link carries
 * `?notice=<id>` and the list shows only that notification's rows (the API's
 * NoticeRows). This strip says so, with a way back to the whole list — the
 * same address without `notice`.
 */
export function NoticeStrip() {
  const params = useSearchParams();
  const pathname = usePathname();
  const t = useT("notification");
  if (!params.get("notice")) return null;
  const rest = new URLSearchParams(params.toString());
  rest.delete("notice");
  const all = rest.toString() ? `${pathname}?${rest}` : pathname;

  return (
    <div className="mb-3 flex flex-wrap items-center gap-2 rounded-md border border-brand/30 bg-brand-subtle px-3 py-2 text-sm text-foreground">
      <BellRing className="size-4 shrink-0 text-brand" aria-hidden />
      <span className="font-medium">{t("notice_only")}</span>
      <Link href={all} className="ml-auto font-semibold text-brand hover:underline">
        {t("notice_show_all")}
      </Link>
    </div>
  );
}
