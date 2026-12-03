"use client";

import { useState } from "react";
import { useRouter } from "next/navigation";
import Link from "next/link";
import { Plus, RefreshCw, RotateCcw, Search } from "lucide-react";
import { Select } from "@/components/ui/select";
import { Input } from "@/components/ui/input";
import { DatePicker } from "@/components/ui/date-picker";
import { MultiPick } from "@/components/erp/multi-pick";
import { cn } from "@/lib/utils";
import { Button, buttonVariants } from "@/components/ui/button";
import { useT } from "@/lib/i18n";

/**
 * The ERP's "Searching Data" card over a list (Commercial & Export, Sales &
 * Shipment …): labelled boxes four to a row, then Search, Reset, the screen's
 * own buttons (Add New) and Refresh. Nothing applies until Search, the same
 * as every Brickland screen.
 *
 * For a list the server filters, `onSearch` receives every field's value
 * ("" for an emptied one) and puts them in the url; Reset sends them all
 * empty.
 *
 * @param {{
 *   fields: { name: string, label: string, type?: "text"|"select"|"date", options?: { value: string, label: string }[], placeholder?: string, all?: boolean }[],
 *   values: Record<string, string>,
 *   onSearch: (values: Record<string, string>) => void,
 *   actions?: React.ReactNode,
 *   addHref?: string | null,
 *   title?: string,
 * }} props
 */
function SearchingData({ fields, values, onSearch, actions = null, addHref = null, title, inline = false, onRefresh }) {
  const t = useT("erp");
  const router = useRouter();
  // `multi` fields hold a list (a dropdown of many ticks); the rest a single value.
  const blank = () => Object.fromEntries(fields.map((f) => [f.name, f.type === "multi" ? [] : ""]));
  const [draft, setDraft] = useState(() => ({ ...blank(), ...Object.fromEntries(fields.map((f) => [f.name, values?.[f.name] ?? (f.type === "multi" ? [] : "")])) }));
  const set = (name, value) => setDraft((d) => ({ ...d, [name]: value }));

  return (
    <section className="rounded-lg border border-border bg-surface p-5">
      <h3 className="mb-3 text-[15px] font-semibold">{title ?? t("searching_data")}</h3>
      <form
        // `inline`: the boxes and the buttons in one row, the buttons on the boxes' bottom line (a short filter).
        className={inline ? "flex flex-wrap items-end gap-4" : "grid gap-4 sm:grid-cols-2 lg:grid-cols-4"}
        onSubmit={(event) => {
          event.preventDefault();
          onSearch(draft);
        }}
      >
        {fields.map((field) => (
          <label key={field.name} className={cn("flex min-w-0 flex-col gap-1.5", inline && "min-w-44 flex-1")}>
            <span className="text-[13px] font-semibold text-foreground">{field.label}</span>
            {field.type === "multi" ? (
              <MultiPick options={field.options ?? []} value={draft[field.name] ?? []} onChange={(value) => set(field.name, value)} placeholder={field.placeholder ?? t("all")} ariaLabel={field.label} limit={field.limit} />
            ) : field.type === "select" ? (
              <Select
                value={draft[field.name] ?? ""}
                onValueChange={(value) => set(field.name, value ?? "")}
                // `all: false` for a choice that is never empty (Open only / All breakdowns).
                options={field.all === false ? (field.options ?? []) : [{ value: "", label: t("all") }, ...(field.options ?? []).filter((o) => o.value !== "")]}
                placeholder={field.all === false ? undefined : t("all")}
                aria-label={field.label}
              />
            ) : field.type === "date" ? (
              // The design system's one date control (dd/MM/yyyy), never the browser's own date box.
              <DatePicker value={draft[field.name] || null} onChange={(value) => set(field.name, value ?? "")} aria-label={field.label} />
            ) : (
              <Input
                type="text"
                value={draft[field.name] ?? ""}
                placeholder={field.placeholder}
                onChange={(event) => set(field.name, event.target.value)}
                aria-label={field.label}
              />
            )}
          </label>
        ))}
        <div className={cn("flex flex-wrap items-end gap-2", inline ? "shrink-0" : "sm:col-span-2 lg:col-span-4")}>
          <Button type="submit">
            <Search /> {t("search")}
          </Button>
          <Button
            type="button"
            variant="outline"
            onClick={() => {
              setDraft(blank());
              onSearch(blank());
            }}
          >
            <RotateCcw /> {t("reset")}
          </Button>
          {addHref ? (
            <Link href={addHref} className={buttonVariants({ variant: "outline" })}>
              <Plus /> {t("add_new")}
            </Link>
          ) : null}
          {actions}
          {/* `onRefresh`: a screen that keeps its rows in its own state reloads them itself. */}
          <Button type="button" variant="outline" onClick={() => (onRefresh ? onRefresh() : router.refresh())}>
            <RefreshCw /> {t("refresh")}
          </Button>
        </div>
      </form>
    </section>
  );
}

export { SearchingData };
