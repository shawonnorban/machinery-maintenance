import { notFound } from "next/navigation";
import { getLocale } from "next-intl/server";
import { ErpPageHeader } from "@/components/layout/erp-page-header";
import { ScreenTabs } from "@/components/erp/screen-tabs";
import { getT } from "@/lib/i18n-server";
import { screenContext } from "@/lib/navigation";
import { SCREENS } from "./screens";

/**
 * Access Control (AnnotechERP 02/01), one Brickland screen per route: the
 * page header (Home › Modules › Access Control › Screen, "NN of MM"), the
 * screen's tab strip (`?tab=`), and the chosen tab's body (screens.js).
 */
export default async function AccessControlScreenPage({
  params,
  searchParams,
}) {
  const { tab: screenKey } = await params;
  const query = await searchParams;
  const render = SCREENS[screenKey];
  if (!render) notFound();

  const [t, tu, te, ts, locale, context] = await Promise.all([
    getT("access"),
    getT("user"),
    getT("erp"),
    getT("settings"),
    getLocale(),
    screenContext(`/access-control/${screenKey}`),
  ]);
  const groupLabel = (group) =>
    ts(`groups.${group}`) === `groups.${group}` ? group : ts(`groups.${group}`);

  const screen = await render({
    t,
    tu,
    te,
    tab: query.tab ?? "records",
    searchParams: query,
    locale,
    groupLabel,
  });
  const active = screen.tabs.some((tab) => tab.key === query.tab)
    ? query.tab
    : "records";
  const body = await screen.body();

  return (
    <>
      <ErpPageHeader
        context={context}
        title={context ? undefined : t(`tabs.${screenKey}`)}
        description={t(`descriptions.${screenKey}`)}
        icon={context ? undefined : "ShieldCheck"}
        moduleCode="ACCESS"
        locale={locale}
      />
      {screen.tabs.length ? (
        <ScreenTabs
          basePath={`/access-control/${screenKey}`}
          active={active}
          tabs={screen.tabs}
        />
      ) : null}
      {body}
    </>
  );
}
