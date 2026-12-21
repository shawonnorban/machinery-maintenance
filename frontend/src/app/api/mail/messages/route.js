import { answer } from "./answer";

/** A page of mails (folder, level, link, filter, search, cursor, per) — see answer.js for why not an action. */
export async function GET(request) {
  return answer(`/messages${new URL(request.url).search}`);
}
