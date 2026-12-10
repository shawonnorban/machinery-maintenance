import { beforeEach, describe, expect, it, vi } from "vitest";

/**
 * Mail step 5 (AnnotechERP 40): what the mail screen keeps in the browser.
 * The rules that matter: it is one person's (somebody else's data is wiped
 * before anything is read), lists keep 30 days, files stay under the cap with
 * the least recently used going first, and a mail written offline reaches the
 * server once — even when the answer to the first try was lost.
 */
async function fresh() {
  vi.resetModules();
  return import("@/lib/mail-offline");
}

const MB = 1048576;
const iso = (daysAgo) => new Date(Date.now() - daysAgo * 86400000).toISOString();

describe("mail offline store", () => {
  beforeEach(async () => {
    const lib = await fresh();
    await lib.wipeMailOffline();
  });

  it("wipes another person's mail before anything is read", async () => {
    const lib = await fresh();
    await lib.claimMailOffline("user-a");
    await lib.saveMessage({ id: "m1", subject: "A's mail" });
    expect((await lib.readMessage("m1"))?.subject).toBe("A's mail");

    await lib.claimMailOffline("user-b");
    expect(await lib.readMessage("m1")).toBeNull();

    // The same person again keeps what they had.
    await lib.saveMessage({ id: "m2", subject: "B's mail" });
    await lib.claimMailOffline("user-b");
    expect((await lib.readMessage("m2"))?.subject).toBe("B's mail");
  });

  it("keeps the last 30 days of a list, but never fewer than the newest 20", async () => {
    const lib = await fresh();
    const many = Array.from({ length: 40 }, (_, i) => ({ id: `r${i}`, received_at: iso(i + 0.5) }));
    expect(lib.trimRows(many)).toHaveLength(30); // half a day … 29.5 days ago

    const old = Array.from({ length: 50 }, (_, i) => ({ id: `o${i}`, received_at: iso(100 + i) }));
    expect(lib.trimRows(old)).toHaveLength(20);

    await lib.claimMailOffline("user-a");
    await lib.saveList(lib.listKey({ type: "folder", id: "f1" }), many);
    expect((await lib.readList("folder:f1:all")).rows).toHaveLength(30);
  });

  it("searches kept rows offline by every word, Bangla too", async () => {
    const lib = await fresh();
    const rows = [
      { id: "1", subject: "PO 4512 — revised quantity", from_name: "H&M Production" },
      { id: "2", subject: "আগামী সোমবার অগ্নি মহড়া", from_name: "প্রশাসন বিভাগ" },
      { id: "3", subject: "Vessel booking", preview: "2 x 40HC confirmed" },
    ];
    expect(lib.searchRows(rows, "po revised").map((r) => r.id)).toEqual(["1"]);
    expect(lib.searchRows(rows, "অগ্নি").map((r) => r.id)).toEqual(["2"]);
    expect(lib.searchRows(rows, "40hc").map((r) => r.id)).toEqual(["3"]);
    expect(lib.searchRows(rows, "")).toHaveLength(3);
  });

  it("keeps files under the cap, dropping the least recently used first", async () => {
    const lib = await fresh();
    await lib.claimMailOffline("user-a");
    const blob = (size) => ({ size, type: "application/pdf" });

    expect(await lib.saveFile({ id: "a", filename: "a.pdf" }, blob(200 * MB), 500 * MB)).toBe(true);
    await new Promise((r) => setTimeout(r, 5));
    expect(await lib.saveFile({ id: "b", filename: "b.pdf" }, blob(200 * MB), 500 * MB)).toBe(true);
    await new Promise((r) => setTimeout(r, 5));
    await lib.readFile("a"); // a was used last
    await new Promise((r) => setTimeout(r, 5));
    expect(await lib.saveFile({ id: "c", filename: "c.pdf" }, blob(200 * MB), 500 * MB)).toBe(true);

    const kept = await lib.keptFiles();
    expect([...kept.ids].sort()).toEqual(["a", "c"]);
    expect(kept.bytes).toBe(400 * MB);

    expect(await lib.saveFile({ id: "d", filename: "huge.zip" }, blob(600 * MB), 500 * MB)).toBe(false);
  });

  it("sends a mail written offline once, even when the first answer was lost", async () => {
    const lib = await fresh();
    await lib.claimMailOffline("user-a");
    await lib.keepPending("k1", "send", { mail_account_id: "acc", mode: "NEW", to: [{ email: "x@y.test" }], subject: "Hi" });

    const save = vi.fn().mockResolvedValue({ status: "ok", data: { id: "out-1" } });
    // First try: the server took it but the answer never came back.
    const send = vi.fn().mockRejectedValueOnce(new TypeError("Failed to fetch"));
    let out = await lib.flushPending({ save, send });
    expect(out.left).toBe(1);
    expect((await lib.readPending("k1")).server_id).toBe("out-1");

    // Second try: the row is no longer a draft — the server says so on save.
    save.mockResolvedValueOnce({ status: "error", errors: { id: ["Already sent."] } });
    out = await lib.flushPending({ save, send });
    expect(out.sent).toBe(1);
    expect(save).toHaveBeenLastCalledWith(expect.objectContaining({ id: "out-1" }));
    expect(send).toHaveBeenCalledTimes(1);
    expect(await lib.listPending()).toHaveLength(0);
  });

  it("leaves a draft an open composer still owns, and marks one the server refused", async () => {
    const lib = await fresh();
    await lib.claimMailOffline("user-a");
    await lib.keepPending("live", "draft", { subject: "being written" });
    await lib.keepPending("bad", "send", { subject: "no To" });
    lib.holdPending("live");

    const save = vi.fn().mockResolvedValue({ status: "error", errors: { to: ["The to field is required."] } });
    const send = vi.fn();
    const out = await lib.flushPending({ save, send });

    expect(out).toMatchObject({ failed: 1, left: 1 });
    expect(save).toHaveBeenCalledTimes(1);
    expect((await lib.readPending("bad")).error).toBe("The to field is required.");
    expect((await lib.readPending("live")).error).toBeNull();
    expect(send).not.toHaveBeenCalled();
  });

  it("wipes everything on sign out", async () => {
    const lib = await fresh();
    await lib.claimMailOffline("user-a");
    await lib.saveMessage({ id: "m1" });
    await lib.keepPending("k", "draft", {});
    await lib.wipeMailOffline();
    expect(await lib.readMessage("m1")).toBeNull();
    expect(await lib.listPending()).toHaveLength(0);
  });
});
