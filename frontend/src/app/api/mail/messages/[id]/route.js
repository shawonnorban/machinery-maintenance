import { answer } from "../answer";

/** One mail (?images=1, ?read=0, ?body=0) — see answer.js for why not an action. */
export async function GET(request, { params }) {
  const { id } = await params;
  return answer(
    `/messages/${encodeURIComponent(id)}${new URL(request.url).search}`,
  );
}
