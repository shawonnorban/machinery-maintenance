/*
 * Post-Budget (AnnotechERP 41): number formatting, the table cell classes,
 * and the money cell's little arithmetic — the Excel habit of typing
 * 221713+37525 into a cell (user's Statement sheet) is kept: the sum is the
 * value.
 */

const n = (v, d = 0) => (v === null || v === undefined || v === "" || Number.isNaN(Number(v)) ? "" : Number(v).toLocaleString("en-US", { minimumFractionDigits: d, maximumFractionDigits: d }));
const money = (v, d = 2) => (v === null || v === undefined || v === "" || Number.isNaN(Number(v)) ? "" : `${Number(v) < 0 ? "-" : ""}$${n(Math.abs(Number(v)), d)}`);
const pct = (v) => (v === null || v === undefined || Number.isNaN(Number(v)) ? "" : `${Number(v).toFixed(2)}%`);

const th = "border border-[#cbd5e1] px-2 py-1.5 font-semibold whitespace-nowrap";
const td = "border border-[#e2e8f0] px-2 py-1";

/**
 * A typed amount as a number: plain ("1,250.50"), or a sum / product with
 * brackets ("221713+37525", "(14019+13980)*0+15008"). Blank is null; text
 * that is not a number or such a sum is NaN.
 */
function amount(raw) {
  const s = String(raw ?? "").replace(/[,\s$]/g, "");
  if (s === "") return null;
  if (!/^[0-9+\-*/().]+$/.test(s)) return Number.NaN;
  let i = 0;
  const peek = () => s[i];
  const num = () => {
    if (peek() === "(") {
      i++;
      const v = expr();
      if (peek() !== ")") throw new Error("bracket");
      i++;
      return v;
    }
    if (peek() === "-") {
      i++;
      return -num();
    }
    const m = /^\d*\.?\d+|^\d+\.?/.exec(s.slice(i));
    if (!m) throw new Error("number");
    i += m[0].length;
    return Number(m[0]);
  };
  const term = () => {
    let v = num();
    while (peek() === "*" || peek() === "/") {
      const op = s[i++];
      const r = num();
      v = op === "*" ? v * r : v / r;
    }
    return v;
  };
  const expr = () => {
    let v = term();
    while (peek() === "+" || peek() === "-") {
      const op = s[i++];
      const r = term();
      v = op === "+" ? v + r : v - r;
    }
    return v;
  };
  try {
    const v = expr();
    return i === s.length && Number.isFinite(v) ? Math.round(v * 10000) / 10000 : Number.NaN;
  } catch {
    return Number.NaN;
  }
}

export { n, money, pct, th, td, amount };
