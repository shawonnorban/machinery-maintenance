"use client";

import { Toast } from "@base-ui/react/toast";
import { CheckCircle2, AlertTriangle, XCircle, Info, X } from "lucide-react";
import { cn } from "@/lib/utils";

/**
 * docs/UI-DESIGN-SYSTEM.md §4: transient confirmation. `ToastProvider` wraps
 * the app (see layout.js); call `useToastManager()` from any client
 * component to fire one: `toastManager.add({ title, description, type })`
 * where `type` is "info" | "success" | "warning" | "danger" (default "info").
 * Shown at the top, in the middle (user, 2026-11-25) — never over what is being
 * worked on below; a refusal (danger) is larger, to be seen from a floor.
 */
const ICONS = { info: Info, success: CheckCircle2, warning: AlertTriangle, danger: XCircle };

// Each kind: a light tint of its colour behind (user, 2026-12-05: like a warning), the bar on the left, the icon's round chip, the time bar along the bottom (user, 2026-12-05).
const TONE = {
  info: { tint: "bg-info/10", border: "border-info/40", bar: "bg-info", chip: "bg-info/15 text-info", timer: "bg-info/60" },
  success: { tint: "bg-success/10", border: "border-success/40", bar: "bg-success", chip: "bg-success/15 text-success", timer: "bg-success/60" },
  warning: { tint: "bg-warning/10", border: "border-warning/40", bar: "bg-warning", chip: "bg-warning/15 text-warning", timer: "bg-warning/60" },
  danger: { tint: "bg-danger/10", border: "border-danger/40", bar: "bg-danger", chip: "bg-danger text-white", timer: "bg-danger/70" },
};

// Base UI's own default when a toast names no timeout.
const DEFAULT_TIMEOUT = 5000;

function ToastProvider({ children }) {
  return (
    <Toast.Provider timeout={DEFAULT_TIMEOUT}>
      {children}
      <ToastViewport />
    </Toast.Provider>
  );
}

function ToastViewport() {
  const { toasts } = Toast.useToastManager();

  return (
    <Toast.Portal>
      {/* Just below the 64 px top bar, so the search box and bell stay in sight. */}
      <Toast.Viewport className="group/toasts pointer-events-none fixed top-[4.5rem] left-1/2 z-[60] flex w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 flex-col gap-2">
        {toasts.map((toastItem) => {
          // An unknown type falls back to info rather than rendering nothing.
          const kind = ICONS[toastItem.type] ? toastItem.type : "info";
          const Icon = ICONS[kind];
          const tone = TONE[kind];
          const danger = kind === "danger";
          const timeout = toastItem.timeout ?? DEFAULT_TIMEOUT;

          return (
            <Toast.Root
              key={toastItem.id}
              toast={toastItem}
              className={cn(
                "pointer-events-auto relative isolate flex items-center gap-3 overflow-hidden rounded-md border bg-surface py-3 pr-3 pl-5 shadow-lg",
                tone.border,
                "transition-all duration-200 ease-out",
                "data-[starting-style]:-translate-y-3 data-[starting-style]:opacity-0",
                "data-[ending-style]:opacity-0",
              )}
            >
              {/* The tint lies over the white, so the card is never see-through to the page. */}
              <span aria-hidden className={cn("absolute inset-0 -z-10", tone.tint)} />
              <span aria-hidden className={cn("absolute inset-y-0 left-0 w-1.5", tone.bar)} />
              <span className={cn("flex shrink-0 items-center justify-center rounded-full", danger ? "size-9" : "size-8", tone.chip)}>
                <Icon className={danger ? "size-5" : "size-4"} />
              </span>
              <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                <Toast.Title className={cn("text-foreground", danger ? "text-base font-semibold" : "text-sm font-medium")} />
                <Toast.Description className="text-sm text-foreground-muted" />
              </div>
              <Toast.Close className="shrink-0 rounded-sm p-1 text-foreground-muted hover:bg-surface-muted hover:text-foreground" aria-label="Dismiss">
                <X className="size-4" />
              </Toast.Close>
              {/* Time left: shrinks to nothing as the toast closes; stands still while the pointer is over the toasts,
                  as Base UI holds the timer then. A toast with no timeout (0) has no bar. */}
              {timeout > 0 && (
                <span
                  aria-hidden
                  className={cn("absolute bottom-0 left-1.5 right-0 h-0.5 origin-left animate-[toast-timer_linear_forwards] group-hover/toasts:[animation-play-state:paused]", tone.timer)}
                  style={{ animationDuration: `${timeout}ms` }}
                />
              )}
            </Toast.Root>
          );
        })}
      </Toast.Viewport>
    </Toast.Portal>
  );
}

const useToastManager = Toast.useToastManager;

export { ToastProvider, useToastManager };
