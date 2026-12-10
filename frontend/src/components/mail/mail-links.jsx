"use client";

import { useEffect, useState } from "react";
import { Check, ExternalLink, Link2, ListFilter, Search, Sparkles, X } from "lucide-react";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { quiet } from "@/lib/busy";
import { mailRecords, mailLink } from "@/app/(app)/mail/actions";

/**
 * Mail (AnnotechERP 40, step 6): joining a mail to a record — an order (by
 * job no), a Pre-Budget, a requisition, a dev sample, an export statement or
 * a buyer. Kinds across the top (only those the person may see), a search,
 * the matches; one click joins. What is joined already shows a tick.
 *
 * @param {{ message: object, types: string[], onClose: () => void, onLinked: (links: object[]) => void }} props
 */
function MailLinkDialog({ message, types, onClose, onLinked }) {
  const t = useT("mail");
  const toast = useToastManager();
  const [type, setType] = useState("all");
  const [q, setQ] = useState("");
  const [results, setResults] = useState(null);
  const [busy, setBusy] = useState(null);
  const linked = new Set((message.links ?? []).map((l) => `${l.type}:${l.ref}`));

  useEffect(() => {
    let gone = false;
    const timer = setTimeout(async () => {
      const res = await quiet(() => mailRecords(type, q.trim()));
      if (!gone) setResults(res.status === "ok" ? res.data.results : []);
    }, 250);
    return () => {
      gone = true;
      clearTimeout(timer);
    };
  }, [type, q]);

  async function link(r) {
    setBusy(`${r.type}:${r.ref}`);
    const res = await quiet(() => mailLink(message.id, r.type, r.ref));
    setBusy(null);
    if (res.status !== "ok") {
      toast.add({ title: Object.values(res.errors ?? {})[0]?.[0] ?? res.message, type: "danger" });
      return;
    }
    toast.add({ title: t("links.added", { name: r.token }), type: "success" });
    onLinked(res.data.links);
  }

  return (
    <Modal open onOpenChange={(next) => !next && onClose()} title={t("links.title")} description={t("links.hint")} className="max-w-2xl">
      <div className="flex flex-col gap-2 text-sm">
        <div role="tablist" className="flex flex-wrap gap-1">
          {["all", ...types].map((k) => (
            <button
              key={k}
              type="button"
              role="tab"
              aria-selected={type === k}
              onClick={() => {
                setType(k);
                setResults(null); // the old kind's matches must not stay under the cursor while the new ones load
              }}
              className={`rounded-sm border px-2 py-0.5 text-xs ${type === k ? "border-brand bg-brand-subtle font-semibold text-brand-hover" : "border-border text-foreground-muted hover:text-foreground"}`}
            >
              {t(`links.kinds.${k}`)}
            </button>
          ))}
        </div>
        <label className="flex h-8 items-center gap-1.5 border border-border bg-surface px-2 focus-within:border-brand">
          <Search className="size-3.5 text-brand" aria-hidden />
          <input
            autoFocus
            value={q}
            onChange={(e) => {
              setQ(e.target.value);
              setResults(null);
            }}
            placeholder={t("links.search")}
            aria-label={t("links.search")}
            className="min-w-0 flex-1 bg-transparent text-sm text-foreground outline-none"
          />
        </label>
        <ul className="max-h-[50vh] min-h-40 overflow-y-auto border border-border">
          {results === null ? <li className="p-4 text-center text-foreground-muted">{t("app.loading")}</li> : null}
          {results?.length === 0 ? <li className="p-4 text-center text-foreground-muted">{q ? t("links.none_found") : t("links.type_more")}</li> : null}
          {(results ?? []).map((r) => {
            const key = `${r.type}:${r.ref}`;
            const on = linked.has(key);
            return (
              <li key={key} className="flex items-center gap-2 border-b border-border/60 px-2 py-1.5 last:border-b-0">
                <span className="shrink-0 rounded-sm bg-surface-muted px-1.5 py-0.5 text-[10px] font-semibold text-foreground-muted uppercase">{t(`links.kinds.${r.type}`)}</span>
                <div className="min-w-0 flex-1">
                  <div className="truncate font-semibold text-foreground">{r.token}</div>
                  {r.sub ? <div className="truncate text-xs text-foreground-muted">{r.sub}</div> : null}
                </div>
                {on ? (
                  <span className="flex items-center gap-1 text-xs text-success">
                    <Check className="size-3.5" aria-hidden /> {t("links.linked")}
                  </span>
                ) : (
                  <Button size="sm" variant="outline" disabled={busy === key} onClick={() => link(r)}>
                    <Link2 /> {t("links.link")}
                  </Button>
                )}
              </li>
            );
          })}
        </ul>
        <div className="flex justify-end">
          <Button variant="outline" onClick={onClose}>
            {t("close")}
          </Button>
        </div>
      </div>
    </Modal>
  );
}

/**
 * The records a mail is joined to, as chips under its header: the record's
 * card in the tooltip, a click opens it; the list button shows every mail
 * joined to it; × takes the link away (not the AI Import one, which only
 * AI Import makes). A record the person may not open shows only that
 * something is joined.
 *
 * @param {{ links: object[], offline?: boolean, onShowMails: (link: object) => void, onRemove: (link: object) => void }} props
 */
function MailLinkChips({ links, offline = false, onShowMails, onRemove }) {
  const t = useT("mail");
  if (!links?.length) return null;
  return (
    <div className="mt-2 flex flex-wrap items-center gap-1 text-xs">
      {links.map((l) => {
        const card = l.card;
        const name = card ? card.token : t("links.no_access");
        const tip = card ? [card.title, card.status, ...(card.fields ?? []).map((f) => `${f.label}: ${f.value}`)].filter(Boolean).join("\n") : t("links.no_access");
        const Icon = l.type === "ai" ? Sparkles : Link2;
        return (
          <span key={l.id} className={`flex items-center gap-0.5 rounded-sm border px-1 py-0.5 ${l.type === "ai" ? "border-violet-300 bg-violet-50 text-violet-700" : "border-success/40 bg-success-subtle text-foreground"}`} title={tip}>
            <Icon className="size-3.5 shrink-0" aria-hidden />
            {l.type !== "ai" ? <span className="text-[10px] font-semibold uppercase opacity-70">{t(`links.kinds.${l.type}`)}</span> : null}
            {card?.url ? (
              <a href={card.url} target="_blank" rel="noopener noreferrer" className="flex items-center gap-0.5 font-semibold hover:underline" aria-label={`${t("links.open")} — ${name}`}>
                {name} <ExternalLink className="size-3" aria-hidden />
              </a>
            ) : (
              <span className="font-semibold">{name}</span>
            )}
            {card?.status ? <span className="text-foreground-muted">· {card.status}</span> : null}
            {l.type !== "ai" ? (
              <button type="button" onClick={() => onShowMails(l)} title={t("links.mails_of")} aria-label={`${t("links.mails_of")} — ${name}`} className="ml-0.5 rounded-sm p-0.5 hover:bg-surface">
                <ListFilter className="size-3" aria-hidden />
              </button>
            ) : null}
            {l.type !== "ai" && !offline ? (
              <button type="button" onClick={() => onRemove(l)} title={t("links.remove")} aria-label={`${t("links.remove")} — ${name}`} className="rounded-sm p-0.5 hover:bg-surface">
                <X className="size-3" aria-hidden />
              </button>
            ) : null}
          </span>
        );
      })}
    </div>
  );
}

export { MailLinkDialog, MailLinkChips };
