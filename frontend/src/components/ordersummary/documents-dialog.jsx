"use client";

import { useState } from "react";
import { Download, ExternalLink, FileText, Loader2, Plus, Trash2, Upload, X } from "lucide-react";
import { cn } from "@/lib/utils";
import { Button, buttonVariants } from "@/components/ui/button";
import { Modal } from "@/components/ui/modal";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { useToastManager } from "@/components/ui/toast";
import { dateTime12 } from "@/lib/clock";
import { useT } from "@/lib/i18n";

const UPLOAD_URL = "/api/order-summary/document-file";

/** What a browser shows in a tab (a PDF, a picture); anything else it can only save. */
const viewable = (mime) => mime === "application/pdf" || String(mime ?? "").startsWith("image/");

/** "12.4 MB" / "830 KB". */
export function fileSize(bytes) {
  const n = Number(bytes) || 0;
  if (n >= 1024 * 1024) return `${(n / (1024 * 1024)).toFixed(1)} MB`;
  return `${Math.max(1, Math.round(n / 1024))} KB`;
}

/**
 * One file sent with its upload progress (fetch has none; a 250 MB tech pack
 * takes a while). Resolves with the API's data, rejects with its message.
 */
function send(file, kind, orderId, onProgress) {
  return new Promise((resolve, reject) => {
    const body = new FormData();
    body.append("kind", kind);
    if (orderId) body.append("order_id", orderId);
    body.append("file", file);
    const xhr = new XMLHttpRequest();
    xhr.open("POST", UPLOAD_URL);
    xhr.setRequestHeader("Accept", "application/json");
    xhr.upload.onprogress = (e) => e.lengthComputable && onProgress(Math.round((e.loaded / e.total) * 100));
    xhr.onload = () => {
      let json = null;
      try {
        json = JSON.parse(xhr.responseText);
      } catch {
        json = null;
      }
      if (xhr.status >= 200 && xhr.status < 300 && json?.data) resolve(json.data);
      else reject(new Error(json?.errors?.file?.[0] ?? json?.errors?.kind?.[0] ?? json?.message ?? (xhr.status === 413 ? "File too large" : `HTTP ${xhr.status}`)));
    };
    xhr.onerror = () => reject(new Error("Network error"));
    xhr.send(body);
  });
}

/**
 * The Document column's dialog (user, 2026-12-04): an order's files under the
 * names of its list, several at once, each with its progress. A row not yet
 * saved keeps its files with its other cells (and may drop them, the file
 * going too); a saved order takes a file at once and keeps it — removed only
 * by an admin. Everyone who sees the order may open its files.
 */
export function DocumentsDialog({ open, onClose, title, row, savedIds = [], config, canAdd, canRemoveSaved, act, onAdded, onRemoved }) {
  const t = useT("ordersummary");
  const toast = useToastManager();
  const kinds = config?.kinds ?? [];
  const maxMb = config?.max_mb ?? 250;
  const saved = Boolean(row?.id) && !row?.isNew;
  // The files the order holds on the server; any other in the list waits for the row's Save (user, 2026-12-04).
  const stored = new Set(savedIds);
  const list = Array.isArray(row?.values?.documents) ? row.values.documents : [];
  const [lines, setLines] = useState([{ kind: "", file: null, pct: null, error: null }]);
  const [busy, setBusy] = useState(false);
  const [removing, setRemoving] = useState(null);
  const [removeBusy, setRemoveBusy] = useState(false);

  const groups = kinds.map((k) => [k, list.filter((e) => e.kind === k)]).filter(([, files]) => files.length);
  // A file under a name since taken off the list still shows, at the end.
  const others = list.filter((e) => !kinds.includes(e.kind));
  if (others.length) groups.push(...[...new Set(others.map((e) => e.kind))].map((k) => [k, others.filter((e) => e.kind === k)]));

  const setLine = (i, patch) => setLines((all) => all.map((l, j) => (j === i ? { ...l, ...patch } : l)));
  const upload = async () => {
    const todo = lines.map((l, i) => [l, i]).filter(([l]) => l.file && l.pct !== 100);
    if (!todo.length) return;
    if (todo.some(([l]) => !l.kind)) {
      toast.add({ title: t("doc.need_kind"), type: "warning" });
      return;
    }
    const big = todo.find(([l]) => l.file.size > maxMb * 1024 * 1024);
    if (big) {
      toast.add({ title: t("doc.too_big", { name: big[0].file.name, mb: maxMb }), type: "danger" });
      return;
    }
    setBusy(true);
    let failed = false;
    for (const [l, i] of todo) {
      setLine(i, { pct: 0, error: null });
      try {
        // Uploaded, but named on the order only with the row's Save — a new row's or one in Bulk Edit alike.
        const data = await send(l.file, l.kind, null, (pct) => setLine(i, { pct: Math.min(pct, 99) }));
        setLine(i, { pct: 100 });
        onAdded(data.entry);
      } catch (e) {
        failed = true;
        setLine(i, { pct: null, error: e.message });
      }
    }
    setBusy(false);
    // Every file in: the lines start again for the next ones.
    if (!failed) setLines([{ kind: "", file: null, pct: null, error: null }]);
  };

  const remove = async () => {
    const entry = removing;
    // A file not saved yet goes at once (its upload with it); a saved one leaves the list now and the order with
    // the row's Save — an admin's act, checked again by the server.
    if (!stored.has(entry.file_id)) {
      setRemoveBusy(true);
      const res = await act("forgetDocument", entry.file_id);
      setRemoveBusy(false);
      if (res?.status !== "success") {
        setRemoving(null);
        toast.add({ title: res?.message ?? "Error", type: "danger" });
        return;
      }
    }
    setRemoving(null);
    onRemoved(entry);
  };

  const removable = (entry) => Boolean(entry?.file_id) && (stored.has(entry.file_id) ? canRemoveSaved : canAdd);

  return (
    <Modal open={open} onOpenChange={(o) => !o && !busy && onClose()} title={`${t("doc.title")}${title ? ` — ${title}` : ""}`} className="max-w-2xl">
      <div onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()} className="flex flex-col gap-4 text-sm">
        <p className={cn("rounded px-3 py-2 text-xs", saved ? "bg-surface-muted text-foreground-muted" : "bg-warning-subtle text-foreground")}>
          {saved ? (canAdd ? t("doc.save_with_row") : t("doc.view_only")) : t("doc.pending")}
        </p>

        {/* The files, by name in the list's order. */}
        {groups.length === 0 ? (
          <p className="py-2 text-center text-foreground-muted">{t("doc.none")}</p>
        ) : (
          <div className="flex flex-col gap-3">
            {groups.map(([kind, files]) => (
              <section key={kind} className="rounded border border-border">
                <h4 className="border-b border-border bg-surface-muted px-3 py-1.5 text-xs font-semibold text-foreground">
                  {kind} <span className="font-normal text-foreground-muted">({files.length})</span>
                </h4>
                <ul className="divide-y divide-border">
                  {files.map((e) => (
                    <li key={e.file_id} className="flex items-center gap-2 px-3 py-2">
                      <FileText className="size-4 shrink-0 text-brand" aria-hidden />
                      <span className="min-w-0 flex-1">
                        <span className="flex items-center gap-1.5">
                          <span className="truncate font-medium text-foreground" title={e.name}>{e.name}</span>
                          {saved && !stored.has(e.file_id) ? <span className="shrink-0 rounded bg-warning-subtle px-1.5 text-[10px] font-semibold text-foreground">{t("doc.unsaved")}</span> : null}
                        </span>
                        <span className="block text-[11px] text-foreground-muted">
                          {fileSize(e.size)} · {t("doc.by_at", { by: e.by_name || "—", at: dateTime12(e.at) })}
                        </span>
                      </span>
                      {viewable(e.mime) ? (
                        // A PDF or a picture opens in a new tab (shown, not saved).
                        <a href={`/api/files/${e.file_id}/view`} target="_blank" rel="noreferrer" className={buttonVariants({ variant: "outline", size: "sm" })}>
                          <ExternalLink className="size-3.5" /> {t("doc.open")}
                        </a>
                      ) : (
                        // Word, Excel, an e-mail: a browser cannot show them, so they are saved — and the button says so.
                        <a href={`/api/files/${e.file_id}/download`} download={e.name} className={buttonVariants({ variant: "outline", size: "sm" })}>
                          <Download className="size-3.5" /> {t("doc.download")}
                        </a>
                      )}
                      {removable(e) ? (
                        <Button type="button" variant="ghost" size="sm" onClick={() => setRemoving(e)} aria-label={`${t("doc.remove")} ${e.name}`} className="text-danger hover:bg-danger-subtle">
                          <Trash2 className="size-3.5" />
                        </Button>
                      ) : null}
                    </li>
                  ))}
                </ul>
              </section>
            ))}
          </div>
        )}

        {/* Upload: a name and a file a line, several lines at once. */}
        {canAdd ? (
          <section className="flex flex-col gap-2 rounded border border-dashed border-brand/40 p-3">
            <h4 className="text-xs font-semibold text-foreground">{t("doc.add_title")}</h4>
            <p className="text-[11px] text-foreground-muted">{t("doc.hint", { mb: maxMb })}</p>
            {lines.map((l, i) => (
              <div key={i} className="flex flex-col gap-1">
                <div className="flex flex-wrap items-center gap-2">
                  <select
                    value={l.kind}
                    onChange={(e) => setLine(i, { kind: e.target.value })}
                    disabled={busy}
                    aria-label={t("doc.kind")}
                    className="h-8 min-w-48 flex-1 rounded-sm border border-border bg-surface px-2 text-sm text-foreground outline-none focus:border-brand"
                  >
                    <option value="">{t("doc.choose_kind")}</option>
                    {kinds.map((k) => (
                      <option key={k} value={k}>
                        {k}
                      </option>
                    ))}
                  </select>
                  <label className={cn(buttonVariants({ variant: "outline", size: "sm" }), "max-w-60 cursor-pointer", busy && "pointer-events-none opacity-60")}>
                    <Upload className="size-3.5 shrink-0" />
                    <span className="truncate">{l.file ? l.file.name : t("doc.choose_file")}</span>
                    <input type="file" accept={config?.accept} className="hidden" disabled={busy} onChange={(e) => setLine(i, { file: e.target.files?.[0] ?? null, pct: null, error: null })} />
                  </label>
                  {l.file ? <span className="text-[11px] text-foreground-muted tabular-nums">{fileSize(l.file.size)}</span> : null}
                  {lines.length > 1 && !busy ? (
                    <button type="button" onClick={() => setLines((all) => all.filter((_, j) => j !== i))} aria-label={t("doc.remove")} className="rounded p-1 text-foreground-subtle hover:text-danger">
                      <X className="size-4" />
                    </button>
                  ) : null}
                </div>
                {l.pct !== null ? (
                  <div className="flex items-center gap-2">
                    <div className="h-1.5 flex-1 overflow-hidden rounded-full bg-surface-muted">
                      <div className={cn("h-full rounded-full transition-[width]", l.pct === 100 ? "bg-success" : "bg-brand")} style={{ width: `${l.pct}%` }} />
                    </div>
                    <span className="w-28 text-right text-[11px] text-foreground-muted tabular-nums">{l.pct === 100 ? t("doc.done") : t("doc.uploading", { pct: l.pct })}</span>
                  </div>
                ) : null}
                {l.error ? <p className="text-[11px] text-danger">{t("doc.failed", { error: l.error })}</p> : null}
              </div>
            ))}
            <div className="flex flex-wrap items-center gap-2 pt-1">
              <Button type="button" variant="outline" size="sm" onClick={() => setLines((all) => [...all, { kind: "", file: null, pct: null, error: null }])} disabled={busy}>
                <Plus className="size-3.5" /> {t("doc.add_line")}
              </Button>
              <Button type="button" size="sm" onClick={upload} disabled={busy || !lines.some((l) => l.file && l.pct !== 100)} className="ml-auto">
                {busy ? <Loader2 className="size-3.5 animate-spin" /> : <Upload className="size-3.5" />} {t("doc.upload")}
              </Button>
            </div>
          </section>
        ) : null}

        <div className="flex justify-end">
          <Button type="button" variant="outline" size="sm" onClick={onClose} disabled={busy}>
            {t("doc.close")}
          </Button>
        </div>
      </div>
      <ConfirmDialog
        open={Boolean(removing)}
        onOpenChange={(o) => !o && setRemoving(null)}
        title={t("doc.remove")}
        description={removing ? t("doc.remove_confirm", { name: removing.name }) : ""}
        confirmLabel={t("doc.remove")}
        cancelLabel={t("doc.close")}
        destructive
        loading={removeBusy}
        onConfirm={remove}
      />
    </Modal>
  );
}

/**
 * The cell: a clear button with how many files there are (user, 2026-12-04: made bigger); on a row open for
 * editing with none yet, an upload button; a row only shown, with none, shows a dash. The dialog lives with the sheet.
 */
export function DocumentsCell({ value, editable, onOpen }) {
  const t = useT("ordersummary");
  const n = Array.isArray(value) ? value.length : 0;
  if (!n && !editable) return <span className="text-foreground-subtle">—</span>;
  const label = n ? t("doc.count", { n }) : t("doc.add_title");
  return (
    <button
      type="button"
      onClick={(e) => {
        e.stopPropagation();
        onOpen();
      }}
      aria-label={label}
      title={label}
      className={cn(
        "mx-auto inline-flex h-8 min-w-14 items-center justify-center gap-1.5 rounded-md border px-2.5 text-sm font-semibold shadow-sm transition-colors",
        n ? "border-brand/30 bg-brand-subtle text-brand hover:bg-brand hover:text-white" : "border-dashed border-brand/50 bg-surface text-brand hover:bg-brand-subtle",
      )}
    >
      {n ? <FileText className="size-[18px]" /> : <Upload className="size-[18px]" />}
      <span className="tabular-nums">{n ? n : "+"}</span>
    </button>
  );
}
