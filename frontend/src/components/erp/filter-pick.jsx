"use client";

import { useEffect, useRef, useState } from "react";
import { ChevronDown } from "lucide-react";
import { cn } from "@/lib/utils";

/**
 * A report filter of many values, kept small (Order Summary's Buyer Month
 * Wise / Pending Summary, Pre-Budget's Create Budget): the picked values on a
 * one-line button — "N selected" past `max` — and a searchable checklist
 * under it. For a picker that shows its values as tags, see `MultiPick`.
 *
 * @param {{
 *   label?: import("react").ReactNode, options: string[], value: string[], onChange: (v: string[]) => void,
 *   labelOf?: (o: string) => string, max?: number,
 *   words: { any: string, picked?: (n: number) => string, search: string, none: string, clear?: string },
 *   className?: string,
 * }} props
 */
function FilterPick({ label, options, value, onChange, labelOf = (o) => o, max = 2, words, className }) {
  const [open, setOpen] = useState(false);
  const [q, setQ] = useState("");
  const box = useRef(null);
  useEffect(() => {
    if (!open) return undefined;
    const close = (e) => box.current && !box.current.contains(e.target) && setOpen(false);
    document.addEventListener("mousedown", close);
    return () => document.removeEventListener("mousedown", close);
  }, [open]);
  const shown = options.filter((o) => String(labelOf(o)).toLowerCase().includes(q.toLowerCase())).slice(0, 300);
  const text = value.length === 0 ? words.any : value.length <= max || !words.picked ? value.map(labelOf).join(", ") : words.picked(value.length);
  return (
    <div ref={box} className={cn("relative flex flex-col gap-1 font-semibold", className)}>
      {label}
      <button type="button" onClick={() => setOpen((o) => !o)} className="flex h-8 min-w-40 items-center justify-between gap-2 rounded border border-border bg-surface px-2 text-left font-normal">
        <span className={cn("max-w-48 truncate", value.length === 0 && "text-foreground-muted")}>{text}</span>
        <ChevronDown className="size-3.5 shrink-0" />
      </button>
      {open ? (
        <div className="absolute top-full z-30 mt-1 w-full min-w-56 rounded border border-border bg-surface p-2 font-normal shadow-lg">
          {options.length > 6 ? <input autoFocus className="mb-2 h-7 w-full rounded border border-border px-2" placeholder={words.search} value={q} onChange={(e) => setQ(e.target.value)} /> : null}
          <div className="max-h-60 overflow-auto">
            {shown.length === 0 ? <p className="p-2 text-foreground-muted">{words.none}</p> : null}
            {shown.map((o) => (
              <label key={o} className="flex cursor-pointer items-center gap-2 rounded px-1 py-0.5 hover:bg-surface-muted">
                <input type="checkbox" checked={value.includes(String(o))} onChange={(e) => onChange(e.target.checked ? [...value, String(o)] : value.filter((v) => v !== String(o)))} />
                <span className="truncate">{labelOf(o)}</span>
              </label>
            ))}
          </div>
          {value.length && words.clear ? (
            <button type="button" className="mt-1 text-[11px] font-semibold text-brand" onClick={() => onChange([])}>
              {words.clear}
            </button>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}

export { FilterPick };
