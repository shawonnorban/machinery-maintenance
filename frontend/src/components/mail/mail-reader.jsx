"use client";

import { CloudDownload, CloudOff, Flag, HardDriveDownload, ImageOff, Paperclip, Reply } from "lucide-react";
import { useT } from "@/lib/i18n";
import { dateTime12 } from "@/lib/clock";

const VIEWABLE = /^(image\/(png|jpe?g|gif|webp)|application\/pdf)$/;

/** 48 KB, 1.3 MB … */
function size(bytes) {
  if (!bytes) return "";
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1048576) return `${Math.round(bytes / 1024)} KB`;
  return `${(bytes / 1048576).toFixed(1)} MB`;
}

function people(list) {
  return (list ?? []).map((a) => (a.name ? `${a.name} <${a.email}>` : a.email)).join("; ");
}

/**
 * The page a mail is shown in: its own document, in an iframe with no
 * scripts and no same-origin (two walls with the backend's cleaning), links
 * opening in a new tab, and a CSP that allows pictures only as the backend
 * left them (data:, or http(s) once the reader asked for pictures).
 */
function frameDoc(html) {
  return `<!doctype html><html><head><meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data: https: http:; style-src 'unsafe-inline'; font-src data:">
<base target="_blank">
<style>body{margin:0;padding:14px 18px;font-family:Calibri,'Segoe UI','Anek Bangla',sans-serif;font-size:14px;line-height:1.5;color:#1f2937;word-wrap:break-word;overflow-wrap:anywhere}img{max-width:100%;height:auto}table{max-width:100%}blockquote{margin:0 0 0 8px;padding-left:10px;border-left:2px solid #cbd5e1;color:#475569}a{color:#1d4ed8}</style>
</head><body>${html}</body></html>`;
}

/**
 * Mail (AnnotechERP 40, step 3): the reading pane, Outlook style — subject,
 * sender with initials, Sent / To / Cc, notes
 * (flagged, replied, pictures held back), the attachments line and the
 * conversation, then the mail itself.
 *
 * Step 5: each attachment can be kept in this browser ("Keep offline"); one
 * kept opens from there when the connection is gone.
 *
 * @param {{ message: object|null, loading: boolean, onShowPictures: () => void, onOpen: (id: string) => void,
 *   kept?: Set<string>, offline?: boolean, onFile?: (a: object, e: Event) => void, onKeep?: (a: object) => void, chips?: import("react").ReactNode }} props
 */
function MailReader({ message, loading, onShowPictures, onTrust, onUntrust, onOpen, kept = new Set(), offline = false, onFile, onKeep, chips = null }) {
  const t = useT("mail");
  if (!message) {
    return <div className="flex flex-1 items-center justify-center p-6 text-sm text-foreground-muted">{loading ? t("app.loading") : t("app.select")}</div>;
  }
  const initials = (message.from_name || message.from_email || "?")
    .split(/\s+/)
    .map((w) => w[0])
    .join("")
    .slice(0, 2)
    .toUpperCase();

  return (
    <div className="flex min-h-0 flex-1 flex-col">
      <div className="border-b border-border px-4 pt-3 pb-2">
        <h2 className="text-lg leading-snug font-semibold break-words text-foreground">{message.subject || "—"}</h2>
        <div className="mt-2 flex gap-3">
          <span className="flex size-11 shrink-0 items-center justify-center bg-brand-subtle text-sm font-bold text-brand-hover" aria-hidden>
            {initials}
          </span>
          <div className="min-w-0 flex-1 text-[13px] leading-relaxed text-foreground-muted">
            <div className="text-sm text-foreground">
              <b>{message.from_name || message.from_email}</b>
              {message.from_name ? <span className="text-foreground-muted"> &lt;{message.from_email}&gt;</span> : null}
            </div>
            <div>
              {t("app.sent")}: {dateTime12(message.sent_at || message.received_at)}
            </div>
            <div className="break-words">
              {t("app.to")}: {people(message.to)}
            </div>
            {message.cc?.length ? (
              <div className="break-words">
                {t("app.cc")}: {people(message.cc)}
              </div>
            ) : null}
          </div>
        </div>
        <div className="mt-2 flex flex-col gap-1 text-xs">
          {message.is_flagged ? (
            <p className="flex items-center gap-1.5 bg-danger-subtle px-2 py-1 text-danger">
              <Flag className="size-3.5" aria-hidden /> {t("app.flagged")}
            </p>
          ) : null}
          {message.is_answered ? (
            <p className="flex items-center gap-1.5 bg-info-subtle px-2 py-1 text-info">
              <Reply className="size-3.5" aria-hidden /> {t("app.answered")}
            </p>
          ) : null}
          {message.blocked_images > 0 ? (
            <p className="flex flex-wrap items-center gap-2 bg-warning-subtle px-2 py-1 text-foreground">
              <ImageOff className="size-3.5 text-warning" aria-hidden /> {t("app.pictures", { n: message.blocked_images })}
              <button type="button" onClick={onShowPictures} className="font-semibold text-brand underline underline-offset-2">
                {t("app.show_pictures")}
              </button>
              {onTrust && message.from_email ? (
                <>
                  <span aria-hidden>·</span>
                  <button type="button" onClick={() => onTrust(false)} className="text-brand underline underline-offset-2">
                    {t("app.always_sender", { email: message.from_email })}
                  </button>
                  <span aria-hidden>·</span>
                  <button type="button" onClick={() => onTrust(true)} className="text-brand underline underline-offset-2">
                    {t("app.always_domain", { domain: message.from_email.split("@")[1] })}
                  </button>
                </>
              ) : null}
            </p>
          ) : null}
          {message.pictures_from && onUntrust ? (
            <p className="flex flex-wrap items-center gap-2 bg-surface-muted px-2 py-1 text-foreground-muted">
              {t("app.pictures_trusted", { who: message.pictures_from === "domain" ? message.from_email.split("@")[1] : message.from_email })}
              <button type="button" onClick={onUntrust} className="text-brand underline underline-offset-2">
                {t("app.pictures_stop")}
              </button>
            </p>
          ) : null}
          {message.truncated ? <p className="bg-surface-muted px-2 py-1 text-foreground-muted">{t("app.truncated")}</p> : null}
        </div>
        {message.attachments?.length ? (
          <div className="mt-2 flex flex-wrap items-center gap-1 border-t border-border pt-2 text-xs">
            <span className="border border-brand/30 bg-brand-subtle px-2 py-0.5 text-brand-hover">{t("app.message")}</span>
            {message.attachments.map((a) => {
              const here = kept.has(a.id);
              return (
                <span key={a.id} className="flex items-center rounded-sm hover:bg-brand-subtle">
                  <a
                    href={`/api/mail/attachments/${a.id}${VIEWABLE.test(a.mime ?? "") ? "?inline=1" : ""}`}
                    target={!offline && VIEWABLE.test(a.mime ?? "") ? "_blank" : undefined}
                    rel="noopener noreferrer"
                    onClick={(e) => onFile?.(a, e)}
                    className={`flex items-center gap-1 px-2 py-0.5 ${offline && !here ? "text-foreground-muted" : "text-foreground"}`}
                    title={a.state === "STORED" ? a.filename : `${a.filename} — ${t("app.on_server")}`}
                  >
                    <Paperclip className="size-3.5 text-foreground-muted" aria-hidden />
                    <span className="max-w-64 truncate">{a.filename}</span>
                    <span className="text-foreground-muted">({size(a.size)})</span>
                    {a.state !== "STORED" ? <span className="text-foreground-muted">☁</span> : null}
                  </a>
                  {onKeep && (!offline || here) ? (
                    <button
                      type="button"
                      onClick={() => !offline && onKeep(a)}
                      disabled={offline}
                      aria-pressed={here}
                      title={here ? t("offline.file_forget") : t("offline.file_keep")}
                      aria-label={`${here ? t("offline.file_forget") : t("offline.file_keep")} — ${a.filename}`}
                      className={`px-1 py-0.5 ${here ? "text-success" : "text-foreground-muted hover:text-brand"}`}
                    >
                      {here ? <HardDriveDownload className="size-3.5" aria-hidden /> : <CloudDownload className="size-3.5" aria-hidden />}
                    </button>
                  ) : null}
                  {offline && !here ? <CloudOff className="mr-1 size-3 text-foreground-muted" aria-label={t("offline.file_not_here")} /> : null}
                </span>
              );
            })}
          </div>
        ) : null}
        {chips}
        {message.thread?.length ? (
          <details className="mt-2 text-xs">
            <summary className="cursor-pointer text-foreground-muted select-none">{t("app.conversation", { n: message.thread.length })}</summary>
            <ul className="mt-1 flex flex-col border-l-2 border-border pl-2">
              {message.thread.map((m) => (
                <li key={m.id}>
                  <button type="button" onClick={() => onOpen(m.id)} className="flex w-full gap-2 py-0.5 text-left hover:text-brand">
                    <span className={m.is_read ? "text-foreground-muted" : "font-semibold text-foreground"}>{m.from}</span>
                    <span className="min-w-0 flex-1 truncate text-foreground-muted">{m.preview}</span>
                    <span className="shrink-0 text-foreground-muted">{dateTime12(m.received_at, { short: true })}</span>
                  </button>
                </li>
              ))}
            </ul>
          </details>
        ) : null}
      </div>
      <iframe
        key={`${message.id}-${message.blocked_images}`}
        title={message.subject || "mail"}
        sandbox="allow-popups allow-popups-to-escape-sandbox"
        referrerPolicy="no-referrer"
        className="min-h-0 w-full flex-1 bg-white"
        srcDoc={frameDoc(message.html)}
      />
    </div>
  );
}

export { MailReader };
