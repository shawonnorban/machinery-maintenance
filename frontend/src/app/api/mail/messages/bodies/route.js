import { answer } from "../answer";

/** Many mails' text at once for the PC copy (up to 25, not marked read) — see answer.js for why not an action. */
export async function POST(request) {
  const { ids } = await request.json().catch(() => ({}));
  return answer("/messages/bodies", {
    method: "POST",
    body: JSON.stringify({ ids: Array.isArray(ids) ? ids : [] }),
  });
}
