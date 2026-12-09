"use client";

import { useMemo, useState, useTransition } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import { RotateCcw, Save, Search, X } from "lucide-react";
import { Card, CardBody, CardDescription, CardFooter, CardHeader, CardTitle, CardTitleGroup } from "@/components/ui/card";
import { Alert } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";

const FLAGS = ["V", "C", "E", "D", "A", "P", "X"];

/** The role's current matrix as menu code => set of fully-granted flags. */
function initialTicks(menus) {
  const ticks = {};
  for (const menu of menus) {
    ticks[menu.code] = FLAGS.filter((flag) => menu.flags[flag] === "all");
  }
  return ticks;
}

/**
 * Role Menu Assignment (AnnotechERP 02/01): pick a role, tick V/C/E/D/A/P/X
 * per screen. A flag the role holds only part of shows as partly granted;
 * ticking it grants the rest, clearing it removes it. Saved as one matrix.
 *
 * The filter bar (user, 2026-12-09: screens were hard to find): Role and
 * Module dropdowns (each module with how many of its screens the role may
 * open) and a screen search. The module and search only narrow what is shown
 * — a tick in a hidden row stays and is saved with the rest; the module is
 * kept in the address (?module=) without a reload, so it stays on a role change.
 */
function RoleMenuMatrix({ roles, grants, modules, saveGrants, locale }) {
  const t = useT("access");
  const router = useRouter();
  const searchParams = useSearchParams();
  const toastManager = useToastManager();
  const [pending, startTransition] = useTransition();
  const [ticks, setTicks] = useState(() => (grants ? initialTicks(grants.menus) : {}));
  const [touched, setTouched] = useState(false);
  const [moduleFilter, setModuleFilter] = useState(() => searchParams.get("module") ?? "");
  const [query, setQuery] = useState("");

  const role = grants?.role;
  const readOnly = !role || role.is_system || role.is_admin;
  const name = (row) => (locale === "bn" && row.name_bn) || row.name;
  const moduleNames = useMemo(() => Object.fromEntries(modules.map((m) => [m.code, name(m)])), [modules, locale]); // eslint-disable-line react-hooks/exhaustive-deps

  const byModule = useMemo(() => {
    const groups = new Map();
    for (const menu of grants?.menus ?? []) {
      if (!groups.has(menu.module)) groups.set(menu.module, []);
      groups.get(menu.module).push(menu);
    }
    return [...groups.entries()];
  }, [grants]);

  // How many screens of a module the role may open (V ticked), for the dropdown and each module's head.
  const opened = (menus) => (role?.is_admin ? menus.length : menus.filter((m) => (ticks[m.code] ?? []).includes("V") || (!(ticks[m.code] ?? []).length && m.flags.V === "some")).length);
  const needle = query.trim().toLowerCase();
  const shown = useMemo(
    () =>
      byModule
        .filter(([code]) => !moduleFilter || code === moduleFilter)
        .map(([code, menus]) => [code, needle ? menus.filter((m) => `${m.name} ${m.name_bn ?? ""} ${m.code}`.toLowerCase().includes(needle)) : menus, menus])
        .filter(([, menus]) => menus.length),
    [byModule, moduleFilter, needle],
  );
  const total = byModule.reduce((n, [, menus]) => n + menus.length, 0);
  const shownCount = shown.reduce((n, [, menus]) => n + menus.length, 0);

  function chooseRole(roleId) {
    if (!roleId || roleId === String(role?.id ?? "")) return;
    if (touched && !window.confirm(t("rmf.leave"))) return;
    const params = new URLSearchParams(searchParams);
    params.set("role", roleId);
    if (moduleFilter) params.set("module", moduleFilter);
    else params.delete("module");
    router.push(`/access-control/role-menu?${params.toString()}`);
  }

  // The module stays in the address for a reload or a shared link, without a round trip.
  function chooseModule(code) {
    setModuleFilter(code ?? "");
    const url = new URL(window.location.href);
    if (code) url.searchParams.set("module", code);
    else url.searchParams.delete("module");
    window.history.replaceState(window.history.state, "", url);
  }

  function toggle(menu, flag, on) {
    setTouched(true);
    setTicks((current) => {
      const flags = new Set(current[menu.code] ?? []);
      if (on) flags.add(flag);
      else flags.delete(flag);
      // Viewing is the precondition of every other action on a screen.
      if (on && flag !== "V" && menu.flags.V) flags.add("V");
      if (!on && flag === "V") flags.clear();
      return { ...current, [menu.code]: [...flags] };
    });
  }

  function save() {
    startTransition(async () => {
      const result = await saveGrants(role.id, ticks);
      if (result.status === "success") {
        toastManager.add({ title: t("grants_saved"), type: "success" });
        setTouched(false);
        router.refresh();
      } else {
        toastManager.add({ title: result.message, type: "danger" });
      }
    });
  }

  return (
    <Card>
      <CardHeader>
        <CardTitleGroup>
          <CardTitle>{t("tabs.role-menu")}</CardTitle>
          <CardDescription>{t("descriptions.role-menu")}</CardDescription>
        </CardTitleGroup>
      </CardHeader>

      <div className="mx-4 mb-3 grid gap-3 rounded-md border border-border bg-surface-muted/60 p-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_minmax(0,1fr)_auto] lg:items-end">
        <label className="flex min-w-0 flex-col gap-1">
          <span className="text-xs font-semibold text-foreground-muted">{t("role")}</span>
          <Select
            value={role ? String(role.id) : ""}
            onValueChange={chooseRole}
            placeholder={t("choose_role")}
            options={roles.map((r) => ({ value: String(r.id), label: `${r.name} (${r.code})${r.is_system ? ` — ${t("system_role")}` : ""}` }))}
            aria-label={t("role")}
          />
        </label>
        <label className="flex min-w-0 flex-col gap-1">
          <span className="text-xs font-semibold text-foreground-muted">{t("module_column")}</span>
          <Select
            value={moduleFilter}
            onValueChange={chooseModule}
            disabled={!grants}
            options={[
              { value: "", label: `${t("rmf.all_modules")} (${total})` },
              ...byModule.map(([code, menus]) => ({ value: code, label: `${moduleNames[code] ?? code} (${opened(menus)}/${menus.length})` })),
            ]}
            aria-label={t("module_column")}
          />
        </label>
        <label className="flex min-w-0 flex-col gap-1">
          <span className="text-xs font-semibold text-foreground-muted">{t("rmf.screen")}</span>
          <div className="relative">
            <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-foreground-muted" />
            <Input value={query} onChange={(e) => setQuery(e.target.value)} placeholder={t("rmf.find")} className="pl-8" disabled={!grants} aria-label={t("rmf.screen")} />
          </div>
        </label>
        <div className="flex items-center gap-2 lg:pb-1.5">
          {moduleFilter || query ? (
            <Button variant="outline" size="sm" onClick={() => { chooseModule(""); setQuery(""); }}>
              <X /> {t("rmf.clear")}
            </Button>
          ) : null}
          {grants ? <span className="text-xs whitespace-nowrap text-foreground-muted">{t("rmf.shown", { shown: shownCount, total })}</span> : null}
        </div>
      </div>

      {role?.is_system ? <Alert variant="info" className="mx-4 mb-2">{t("system_role_note")}</Alert> : null}
      {role?.is_admin ? <Alert variant="warning" className="mx-4 mb-2">{t("admin_role_note")}</Alert> : null}

      {grants ? (
        <CardBody className="overflow-x-auto p-0">
          <table className="w-full min-w-max text-sm">
            <thead>
              <tr className="bg-primary text-left text-primary-foreground">
                <th className="px-3 py-2.5 font-semibold">{t("menu")}</th>
                {FLAGS.map((flag) => (
                  <th key={flag} className="px-2 py-2.5 text-center font-semibold" title={t(`flags.${flag}`)}>
                    {flag}
                    <span className="block text-[10px] font-normal opacity-80">{t(`flags.${flag}`)}</span>
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {shown.length === 0 ? (
                <tr>
                  <td colSpan={FLAGS.length + 1} className="px-3 py-8 text-center text-foreground-muted">{t("rmf.none")}</td>
                </tr>
              ) : null}
              {shown.map(([moduleCode, menus, all]) => (
                <ModuleRows
                  key={moduleCode}
                  title={moduleNames[moduleCode] ?? moduleCode}
                  count={t("rmf.module_open", { n: opened(all), total: all.length })}
                  menus={menus}
                  ticks={ticks}
                  readOnly={readOnly}
                  isAdmin={role.is_admin}
                  name={name}
                  onToggle={toggle}
                  t={t}
                />
              ))}
            </tbody>
          </table>
        </CardBody>
      ) : null}

      {grants && !readOnly ? (
        <CardFooter className="flex justify-end gap-2">
          <Button variant="outline" size="sm" onClick={() => { setTicks(initialTicks(grants.menus)); setTouched(false); }} disabled={!touched || pending}>
            <RotateCcw /> {t("revert")}
          </Button>
          <Button size="sm" onClick={save} loading={pending} disabled={!touched}>
            <Save /> {t("save")}
          </Button>
        </CardFooter>
      ) : null}
    </Card>
  );
}

function ModuleRows({ title, count, menus, ticks, readOnly, isAdmin, name, onToggle, t }) {
  return (
    <>
      <tr className="bg-surface-muted">
        <td colSpan={FLAGS.length + 1} className="px-3 py-2 text-xs font-semibold tracking-wider text-foreground-muted uppercase">
          {title}
          <span className="ml-2 font-normal tracking-normal normal-case">· {count}</span>
        </td>
      </tr>
      {menus.map((menu) => (
        <tr key={menu.code} className="border-b border-border last:border-0">
          <td className="px-3 py-2">{name(menu)}</td>
          {FLAGS.map((flag) => {
            const state = menu.flags[flag];
            if (!state) {
              return (
                <td key={flag} className="px-2 py-2 text-center text-foreground-muted" title={t("flag_unavailable")}>
                  —
                </td>
              );
            }
            const ticked = isAdmin || (ticks[menu.code] ?? []).includes(flag);
            const partial = !ticked && state === "some" && !(ticks[menu.code] ?? []).length;
            return (
              <td key={flag} className="px-2 py-2 text-center">
                <Checkbox
                  checked={ticked}
                  indeterminate={partial}
                  disabled={readOnly}
                  onCheckedChange={(on) => onToggle(menu, flag, on)}
                  aria-label={`${name(menu)} — ${t(`flags.${flag}`)}${partial ? ` (${t("partial")})` : ""}`}
                />
              </td>
            );
          })}
        </tr>
      ))}
    </>
  );
}

export { RoleMenuMatrix };
