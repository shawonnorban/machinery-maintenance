"use client";

import { useState } from "react";
import { Camera, Loader2 } from "lucide-react";
import { useT } from "@/lib/i18n";

/**
 * The odometer photo (user, 2026-12-02: mandatory with the km at a trip's or
 * a day's start and end). Taken with the phone's camera or picked from the
 * gallery, stored at once through /api/transport/photo; `onChange` gets the
 * stored file's id (or null while none).
 *
 * @param {{ label: string, value: string|null, onChange: (id: string|null) => void, required?: boolean, hint?: string }} props
 */
function PhotoInput({ label, value, onChange, required = true, hint }) {
  const t = useT("transport");
  const [preview, setPreview] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  async function pick(event) {
    const file = event.target.files?.[0];
    if (!file) return;
    setBusy(true);
    setError(null);
    onChange(null);
    setPreview(URL.createObjectURL(file));
    const body = new FormData();
    body.set("file", file);
    try {
      const response = await fetch("/api/transport/photo", { method: "POST", body });
      const json = await response.json();
      if (!response.ok) throw new Error(json?.errors?.file?.[0] ?? json?.message ?? t("photo.failed"));
      onChange(json.data?.id ?? json.id);
    } catch (e) {
      setError(e.message);
      setPreview(null);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="flex flex-col gap-1.5 text-sm font-semibold">
      {label}
      {required ? " *" : null}
      <label className="flex cursor-pointer items-center gap-3 rounded-md border border-dashed border-border-strong p-2 font-normal hover:bg-surface-muted">
        {preview ? (
          // eslint-disable-next-line @next/next/no-img-element
          <img src={preview} alt="" className="size-16 rounded object-cover" />
        ) : (
          <span className="flex size-16 items-center justify-center rounded bg-surface-muted text-foreground-muted">
            <Camera className="size-6" />
          </span>
        )}
        <span className="flex flex-col">
          <span>{busy ? t("photo.uploading") : value ? t("photo.done") : t("photo.take")}</span>
          <span className="text-xs text-foreground-muted">{hint ?? t("photo.hint")}</span>
        </span>
        {busy ? <Loader2 className="ml-auto size-4 animate-spin" /> : null}
        <input type="file" accept="image/*" capture="environment" className="sr-only" onChange={pick} aria-label={label} />
      </label>
      {error ? <span className="text-xs font-normal text-danger">{error}</span> : null}
    </div>
  );
}

export { PhotoInput };
