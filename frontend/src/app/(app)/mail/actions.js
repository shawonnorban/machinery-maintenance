"use server";

import { apiFetch } from "@/lib/api-server";
import { ApiError } from "@/lib/api-error";

/*
 * Mail (AnnotechERP 40) step 3: the mail screen's calls — the folder tree,
 * a page of mails, one mail, read / flag / move, Send/Receive and the
 * person's levels. Each answers { status: "ok", data } or { status: "error" }.
 */

async function call(method, url, payload) {
  try {
    const data = await apiFetch(`/mail${url}`, {
      method,
      ...(payload === undefined ? {} : { body: JSON.stringify(payload) }),
    });
    return { status: "ok", data };
  } catch (error) {
    if (error instanceof ApiError) return { status: "error", message: error.message, errors: error.errors };
    throw error;
  }
}

const qs = (query) => {
  const q = new URLSearchParams(Object.entries(query ?? {}).filter(([, v]) => v !== undefined && v !== null && v !== ""));
  return q.size ? `?${q}` : "";
};
const no = (value) => encodeURIComponent(value);

async function mailWorkspace() {
  return call("GET", "/workspace");
}
// A page of mails, one mail and many mails' text are read through /api/mail/messages (components/mail/mail-read.js): actions run one at a time.
async function mailFlags(ids, flags) {
  return call("POST", "/messages/flags", { ids, ...flags });
}
async function mailMove(ids, to) {
  return call("POST", "/messages/move", { ids, to });
}
/** Adds Inbox mails to a level by hand, or (`remove`) takes back what was added by hand. */
async function mailPlace(ids, level, remove = false) {
  return call("POST", "/messages/level", { ids, level, remove });
}
/** "Always show pictures" from this sender, or (`domain`) anyone at their domain; and back. */
async function mailTrustSender(email, domain = false) {
  return call("POST", "/picture-senders", { email, domain });
}
async function mailUntrustSender(email) {
  return call("DELETE", `/picture-senders${qs({ email })}`);
}
async function mailRefresh() {
  return call("POST", "/refresh", {});
}
async function mailSaveLevel(level) {
  const { id, ...body } = level;
  return id ? call("PATCH", `/levels/${no(id)}`, body) : call("POST", "/levels", body);
}
async function mailDeleteLevel(id) {
  return call("DELETE", `/levels/${no(id)}`);
}

// Step 4: writing and sending.
async function mailComposeStart(mode, message, from) {
  return call("GET", `/compose${qs({ mode, message, from })}`);
}
async function mailOutgoingList(box) {
  return call("GET", `/outgoing${qs({ box })}`);
}
async function mailOutgoingShow(id) {
  return call("GET", `/outgoing/${no(id)}`);
}
async function mailSaveDraft(draft) {
  return call("POST", "/outgoing", draft);
}
async function mailSend(draft) {
  return call("POST", "/outgoing/send", draft);
}
async function mailDeleteOutgoing(id) {
  return call("DELETE", `/outgoing/${no(id)}`);
}
async function mailDropUpload(id) {
  return call("DELETE", `/uploads/${no(id)}`);
}
async function mailSuggest(q) {
  return call("GET", `/suggest${qs({ q })}`);
}
async function mailContacts() {
  return call("GET", "/contacts");
}
async function mailSaveContact(contact) {
  const { id, ...body } = contact;
  return id ? call("PATCH", `/contacts/${no(id)}`, body) : call("POST", "/contacts", body);
}
async function mailDeleteContact(id) {
  return call("DELETE", `/contacts/${no(id)}`);
}
async function mailSignatures() {
  return call("GET", "/signatures");
}
async function mailSaveSignature(sig) {
  const { id, ...body } = sig;
  return id ? call("PATCH", `/signatures/${no(id)}`, body) : call("POST", "/signatures", body);
}
async function mailDeleteSignature(id) {
  return call("DELETE", `/signatures/${no(id)}`);
}

// Step 6: the mail and the rest of the ERP.
async function mailRecords(type, q) {
  return call("GET", `/records${qs({ type, q })}`);
}
async function mailLink(id, type, ref) {
  return call("POST", `/messages/${no(id)}/links`, { type, ref });
}
async function mailUnlink(id, link) {
  return call("DELETE", `/messages/${no(id)}/links/${no(link)}`);
}
async function mailAiImport(id) {
  return call("POST", `/messages/${no(id)}/ai-import`, {});
}

export {
  mailWorkspace, mailFlags, mailMove, mailPlace, mailTrustSender, mailUntrustSender, mailRefresh, mailSaveLevel, mailDeleteLevel,
  mailComposeStart, mailOutgoingList, mailOutgoingShow, mailSaveDraft, mailSend, mailDeleteOutgoing, mailDropUpload, mailSuggest,
  mailContacts, mailSaveContact, mailDeleteContact, mailSignatures, mailSaveSignature, mailDeleteSignature,
  mailRecords, mailLink, mailUnlink, mailAiImport,
};
