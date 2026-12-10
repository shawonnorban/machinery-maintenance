"use client";

import { useEffect, useRef, useState } from "react";
import { ChevronDown, X } from "lucide-react";
import { cn } from "@/lib/utils";

/**
 * Post-Budget (AnnotechERP 41): a searchable single pick — a contract, a
 * supplier. `options` are { value, label, hint? }; the list shows the first
 * hundred that match what is typed.
 */
function SearchPick({ options, value, onChange, placeholder, empty, disabled, clearable, className, ariaLabel }) {
  const [open, setOpen] = useState(false);
  const [q, setQ] = useState("");
  const box = useRef(null);
  useEffect(() => {
    if (!open) return undefined;
    const close = (e) => box.current && !box.current.contains(e.target) && setOpen(false);
    document.addEventListener("mousedown", close);
    return () => document.removeEventListener("mousedown", close);
  }, [open]);
  const needle = q.trim().toLowerCase();
  const shown = (needle ? options.filter((o) => `${o.label} ${o.hint ?? ""}`.toLowerCase().includes(needle)) : options).slice(0, 100);
  const current = options.find((o) => o.value === value);
  return (
    <div ref={box} className={cn("relative", className)}>
      <button type="button" disabled={disabled} onClick={() => setOpen((o) => !o)} aria-label={ariaLabel} className="flex h-8 w-full items-center justify-between gap-2 rounded border border-border-strong bg-surface px-2 text-left disabled:bg-surface-muted">
        <span className={cn("truncate", current ? "font-semibold" : "text-foreground-muted")}>{current ? current.label : placeholder}</span>
        <span className="flex shrink-0 items-center gap-1">
          {clearable && current ? (
            <X
              className="size-3.5 text-foreground-muted hover:text-danger"
              onClick={(e) => {
                e.stopPropagation();
                onChange(null);
              }}
            />
          ) : null}
          <ChevronDown className="size-3.5" />
        </span>
      </button>
      {open ? (
        <div className="absolute top-full z-30 mt-1 w-full min-w-72 rounded border border-border bg-surface p-2 shadow-lg">
          <input autoFocus className="mb-2 h-8 w-full rounded border border-border px-2" placeholder={placeholder} value={q} onChange={(e) => setQ(e.target.value)} />
          <div className="max-h-72 overflow-auto">
            {shown.length === 0 ? <p className="p-2 text-foreground-muted">{empty}</p> : null}
            {shown.map((o) => (
              <button
                type="button"
                key={o.value}
                className={cn("flex w-full items-center justify-between gap-3 rounded px-2 py-1 text-left hover:bg-surface-muted", o.value === value && "bg-brand-subtle")}
                onClick={() => {
                  onChange(o);
                  setOpen(false);
                  setQ("");
                }}
              >
                <span className="shrink-0 whitespace-nowrap font-semibold">{o.label}</span>
                {o.hint ? <span className="min-w-0 truncate text-right text-[11px] text-foreground-muted" title={o.hint}>{o.hint}</span> : null}
              </button>
            ))}
          </div>
        </div>
      ) : null}
    </div>
  );
}

export { SearchPick };
