import { notFound } from "next/navigation";
import { getLocale } from "next-intl/server";
import { apiFetch } from "@/lib/api-server";
import { ErpPageHeader } from "@/components/layout/erp-page-header";
import { getT } from "@/lib/i18n-server";
import { screenContext } from "@/lib/navigation";
import { SCREENS } from "./screens";

/**
 * Transport (AnnotechERP 39), one screen per route. Step 1: the fleet lists
 * (one card each, New and Edit shown only to whoever may change them), the
 * maintenance bills brought over from norbangroup-erp, and setup.
 */
export default async function TransportPage({ params, searchParams }) {
  const { screen: key } = await params;
  const query = await searchParams;
  const render = SCREENS[key];
  if (!render) notFound();

  const [t, locale, context, permissions] = await Promise.all([
    getT("transport"),
    getLocale(),
    screenContext(`/transport/${key}`),
    apiFetch("/auth/permissions"),
  ]);

  return (
    <>
      <ErpPageHeader
        context={context}
        title={context ? undefined : t(`screens.${key}`)}
        description={t(`descriptions.${key}`)}
        icon={context ? undefined : "Bus"}
        moduleCode="TRANSPORT"
        locale={locale}
      />
      {await render({
        t,
        searchParams: query,
        permissions: permissions.permissions,
      })}
    </>
  );
}
