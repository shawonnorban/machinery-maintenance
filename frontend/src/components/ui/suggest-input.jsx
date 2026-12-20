"use client";

import { useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { cn } from "@/lib/utils";
import { Input } from "@/components/ui/input";

const SHOWN = 60;

/**
 * A text box that suggests from a list as you type (user, 2026-12-20) — in
 * place of the browser's <datalist>, whose list each browser draws its own way
 * (Firefox: rounded, its own font) and nobody can style. The list here is the
 * app's: square, under the box, ↑ ↓ to move, Enter or a click to take, Escape
 * to close; anything may still be typed. The box's own keys (a sheet cell's
 * Enter / Tab) run when the list has nothing to do with them.
 *
 *   options: list of strings · plain: a bare <input> (a sheet cell) instead of
 *   the shared Input · every other prop goes to the box.
 */
function SuggestInput({ options = [], plain = false, value, onChange, onKeyDown, onFocus, onBlur, ref, ...props }) {
  const listId = useId();
  const box = useRef(null);
  const list = useRef(null);
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(-1);
  const [place, setPlace] = useState(null);

  const needle = String(value ?? "").trim().toLowerCase();
  const matches = useMemo(() => {
    const all = [...new Set(options.map((o) => String(o ?? "")).filter(Boolean))];
    if (!needle) return all;
    // Starting with what was typed first, then containing it.
    const starts = all.filter((o) => o.toLowerCase().startsWith(needle));
    const within = all.filter((o) => !o.toLowerCase().startsWith(needle) && o.toLowerCase().includes(needle));
    return [...starts, ...within];
  }, [options, needle]);
  const shown = matches.slice(0, SHOWN);
  // Nothing to suggest once the box holds exactly the one match.
  const visible = open && shown.length > 0 && !(shown.length === 1 && shown[0].toLowerCase() === needle);

  // Under the box (above it when there is no room below), kept there as the page or a dialog scrolls.
  useLayoutEffect(() => {
    if (!visible) return undefined;
    const measure = () => {
      const r = box.current?.getBoundingClientRect();
      if (!r) return;
      const below = window.innerHeight - r.bottom;
      setPlace(below < 220 && r.top > below ? { left: r.left, width: r.width, bottom: window.innerHeight - r.top + 2 } : { left: r.left, width: r.width, top: r.bottom + 2 });
    };
    measure();
    window.addEventListener("resize", measure);
    window.addEventListener("scroll", measure, true);
    return () => {
      window.removeEventListener("resize", measure);
      window.removeEventListener("scroll", measure, true);
    };
  }, [visible]);

  useEffect(() => {
    if (active >= 0) list.current?.querySelector(`[data-index="${active}"]`)?.scrollIntoView({ block: "nearest" });
  }, [active]);

  const setBox = (node) => {
    box.current = node;
    if (typeof ref === "function") ref(node);
    else if (ref) ref.current = node;
  };
  const take = (v) => {
    onChange?.({ target: { value: v }, currentTarget: { value: v } });
    setOpen(false);
    setActive(-1);
  };
  const keys = (e) => {
    if (visible && (e.key === "ArrowDown" || e.key === "ArrowUp")) {
      e.preventDefault();
      e.stopPropagation();
      setActive((a) => Math.max(0, Math.min(shown.length - 1, a + (e.key === "ArrowDown" ? 1 : -1))));
      return;
    }
    if (visible && e.key === "Enter" && active >= 0) {
      e.preventDefault();
      e.stopPropagation();
      take(shown[active]);
      return;
    }
    if (visible && e.key === "Escape") {
      // The list closes; the dialog or cell around it stays.
      e.preventDefault();
      e.stopPropagation();
      setOpen(false);
      return;
    }
    if (!open && e.key === "ArrowDown") {
      setOpen(true);
      return;
    }
    onKeyDown?.(e);
  };

  const field = {
    ...props,
    ref: setBox,
    value,
    autoComplete: "off",
    role: "combobox",
    "aria-autocomplete": "list",
    "aria-expanded": visible,
    "aria-controls": visible ? listId : undefined,
    onChange: (e) => {
      onChange?.(e);
      setOpen(true);
      setActive(-1);
    },
    onKeyDown: keys,
    onFocus: (e) => {
      setOpen(true);
      onFocus?.(e);
    },
    onBlur: (e) => {
      setOpen(false);
      onBlur?.(e);
    },
  };

  return (
    <>
      {plain ? <input {...field} /> : <Input {...field} />}
      {visible && place
        ? createPortal(
            <ul
              ref={list}
              id={listId}
              role="listbox"
              // Square, over a dialog (z-50) and a Full Screen sheet; under a toast's own layer it never meets.
              className="fixed z-[60] max-h-60 overflow-auto rounded-none border border-border-strong bg-surface py-0.5 text-[12px] shadow-md"
              style={place}
            >
              {shown.map((o, i) => (
                <li
                  key={o}
                  data-index={i}
                  role="option"
                  aria-selected={i === active}
                  // mousedown, not click: the box keeps its focus until the value is taken.
                  onMouseDown={(e) => {
                    e.preventDefault();
                    take(o);
                  }}
                  onMouseEnter={() => setActive(i)}
                  className={cn("cursor-pointer truncate px-2.5 py-1.5", i === active ? "bg-brand text-brand-foreground" : o.toLowerCase() === needle ? "font-semibold" : "text-foreground")}
                >
                  {o}
                </li>
              ))}
              {matches.length > shown.length ? <li className="px-2.5 py-1 text-[11px] text-foreground-muted">+{matches.length - shown.length}</li> : null}
            </ul>,
            document.body,
          )
        : null}
    </>
  );
}

export { SuggestInput };
