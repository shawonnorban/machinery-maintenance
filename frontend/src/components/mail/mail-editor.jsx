"use client";

import { useEffect, useRef, useState } from "react";
import {
  AlignCenter,
  AlignLeft,
  AlignRight,
  Baseline,
  BetweenHorizontalEnd,
  BetweenHorizontalStart,
  BetweenVerticalEnd,
  BetweenVerticalStart,
  Bold,
  Captions,
  ChevronDown,
  Columns3,
  Eraser,
  Grid2x2X,
  Highlighter,
  ImagePlus,
  IndentDecrease,
  IndentIncrease,
  Italic,
  Link2,
  List,
  ListOrdered,
  Minus,
  PaintBucket,
  Redo2,
  Rows3,
  SquareDashed,
  Strikethrough,
  Subscript,
  Superscript,
  Table,
  TextWrap,
  Trash2,
  Underline,
  Undo2,
} from "lucide-react";

/*
 * Mail (AnnotechERP 40; the user, 2026-12-21: "সিগনেচার ইউজার তার ইচ্ছে মতো
 * বানাবে। টেক্সট এডিটরে আউটলুক এর…"): the formatting bar of Outlook's
 * message editor, shared by a new mail and the signature editor — font, size,
 * bold / italic / underline / strike, font colour and highlight, alignment,
 * bullets / numbering / indent, link, picture, table, line, clear formatting.
 *
 * Everything is written as inline styles (styleWithCSS), the only kind every
 * mail program shows. A picture goes in as a data: URI, made at most 600 px
 * wide; the mail that is sent carries it as an inline picture (cid:), which
 * Outlook and Gmail show (OutgoingComposer).
 */

const FONTS = [
  "Calibri",
  "Arial",
  "Segoe UI",
  "Times New Roman",
  "Georgia",
  "Verdana",
  "Tahoma",
  "Trebuchet MS",
  "Courier New",
];
const SIZES = [8, 9, 10, 11, 12, 14, 16, 18, 20, 24, 28, 36];
const PICTURE_WIDTH = 600;
const PICTURE_TYPES = /^image\/(png|jpe?g|gif|webp)$/;

// Tables (user, 2026-12-21: "Signature-এ টেবিল যোগ করার ব্যবস্থা দাও"): Outlook's grid to pick the size, then the
// tools for the table the cursor is in. Inline styles only, as every mail program needs; a table without borders
// (a logo beside the name) shows dashed guides while it is written, not in the mail (GUIDES, on .mail-edit editors).
const GRID_ROWS = 8;
const GRID_COLS = 10;
const BORDER = "1px solid #bfbfbf";
const CELL_STYLE = `padding:4px 8px;vertical-align:top;border:${BORDER};min-width:48px`;
const GUIDES = [
  ".mail-edit td[style*='border: none']{outline:1px dashed #cbd5e1;outline-offset:-1px}",
  ".mail-edit sup{vertical-align:super;font-size:smaller}.mail-edit sub{vertical-align:sub;font-size:smaller}",
].join("");

// Outlook's Styles gallery, kept to what a mail needs; each block carries its look inline so the mail shows it too.
const STYLES = [
  ["p", "style_normal", ""],
  ["h1", "style_h1", "font-size:20pt;font-weight:600;margin:6px 0"],
  ["h2", "style_h2", "font-size:16pt;font-weight:600;margin:6px 0"],
  ["h3", "style_h3", "font-size:13pt;font-weight:600;margin:6px 0"],
  [
    "blockquote",
    "style_quote",
    "border-left:3px solid #cbd5e1;padding-left:10px;color:#555555;margin:6px 0",
  ],
];

function tableHtml(rows, cols) {
  const row = `<tr>${`<td style="${CELL_STYLE}"><br></td>`.repeat(cols)}</tr>`;
  return `<table style="border-collapse:collapse"><tbody>${row.repeat(rows)}</tbody></table><p><br></p>`;
}

/** An empty copy of a cell, keeping its look (padding, border, width) but not its text. */
function emptyCell(cell) {
  const copy = cell.cloneNode(false);
  copy.innerHTML = "<br>";
  return copy;
}

// Colours as Outlook offers them (user, 2026-12-21: "মেইল ও সিগনেচার এডিটর এ কালার নেই"): the Office theme row
// with its lighter and darker shades, the standard colours, the highlight pens, and More colours… for any other.
const THEME = [
  "#FFFFFF",
  "#000000",
  "#E7E6E6",
  "#44546A",
  "#4472C4",
  "#ED7D31",
  "#A5A5A5",
  "#FFC000",
  "#5B9BD5",
  "#70AD47",
];
const STANDARD = [
  "#C00000",
  "#FF0000",
  "#FFC000",
  "#FFFF00",
  "#92D050",
  "#00B050",
  "#00B0F0",
  "#0070C0",
  "#002060",
  "#7030A0",
];
const PENS = [
  "#FFFF00",
  "#00FF00",
  "#00FFFF",
  "#FF00FF",
  "#0000FF",
  "#FF0000",
  "#000080",
  "#008080",
  "#008000",
  "#800080",
  "#800000",
  "#808000",
  "#808080",
  "#C0C0C0",
  "#000000",
];

/** A colour moved toward white (amount > 0) or black (amount < 0), as Office makes a theme colour's shades. */
function shade(hex, amount) {
  const rgb = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16));
  const mixed = rgb.map((v) =>
    Math.round(amount > 0 ? v + (255 - v) * amount : v * (1 + amount)),
  );
  return `#${mixed.map((v) => v.toString(16).padStart(2, "0")).join("")}`.toUpperCase();
}
const THEME_SHADES = [0.8, 0.6, 0.4, -0.25, -0.5].map((a) =>
  THEME.map((c) =>
    c === "#FFFFFF"
      ? shade(c, -(Math.abs(a) * 0.5 + 0.05))
      : c === "#000000"
        ? shade(c, Math.abs(a) * 0.6 + 0.05)
        : shade(c, a),
  ),
);

/** Outlook's colour button: the letter or the pen with the last colour under it (a click applies it), and the list beside. */
function ColorMenu({
  icon: Icon,
  label,
  pickLabel,
  first,
  highlight,
  none,
  onPick,
  t,
}) {
  const noneValue = none?.value ?? (highlight ? "transparent" : "#000000");
  const noneLabel =
    none?.label ?? (highlight ? t("compose.no_color") : t("compose.automatic"));
  const [open, setOpen] = useState(false);
  const [current, setCurrent] = useState(first);
  const box = useRef(null);
  const more = useRef(null);
  useEffect(() => {
    if (!open) return undefined;
    const away = (e) => !box.current?.contains(e.target) && setOpen(false);
    document.addEventListener("mousedown", away);
    return () => document.removeEventListener("mousedown", away);
  }, [open]);
  const pick = (c, keep = true) => {
    if (keep) setCurrent(c);
    onPick(c);
  };
  const swatch = (c) => (
    <button
      key={c}
      type="button"
      title={c}
      aria-label={c}
      onMouseDown={(e) => e.preventDefault()}
      onClick={() => {
        setOpen(false);
        pick(c);
      }}
      className="size-4 border border-border hover:outline hover:outline-2 hover:outline-brand"
      style={{ background: c }}
    />
  );
  const heading = (text) => (
    <span className="text-[11px] font-semibold text-foreground-muted">
      {text}
    </span>
  );

  return (
    <span ref={box} className="relative flex items-center">
      <button
        type="button"
        title={label}
        aria-label={label}
        onMouseDown={(e) => e.preventDefault()}
        onClick={() => pick(current)}
        className="flex flex-col items-center rounded-l-sm px-1 pt-0.5 text-foreground-muted hover:bg-brand-subtle hover:text-foreground"
      >
        <Icon className="size-4" aria-hidden />
        <span
          className="mt-px h-1 w-4 rounded-[1px] border border-border/60"
          style={{ background: current }}
        />
      </button>
      <button
        type="button"
        title={pickLabel}
        aria-label={pickLabel}
        onMouseDown={(e) => e.preventDefault()}
        onClick={() => setOpen((o) => !o)}
        className="self-stretch rounded-r-sm px-px text-foreground-muted hover:bg-brand-subtle hover:text-foreground"
      >
        <ChevronDown className="size-3" aria-hidden />
      </button>
      {open ? (
        <span className="absolute left-0 top-8 z-30 flex w-max flex-col gap-1.5 rounded-md border border-border bg-surface p-2 shadow-lg">
          <button
            type="button"
            onMouseDown={(e) => e.preventDefault()}
            onClick={() => {
              setOpen(false);
              pick(noneValue, false);
            }}
            className="flex items-center gap-2 rounded-sm px-1 py-0.5 text-left text-xs text-foreground hover:bg-brand-subtle"
          >
            <span
              className="size-4 border border-border"
              style={{ background: noneValue }}
            />
            {noneLabel}
          </button>
          {highlight ? (
            <span className="grid grid-cols-5 gap-1">{PENS.map(swatch)}</span>
          ) : (
            <>
              {heading(t("compose.theme_colors"))}
              <span className="grid grid-cols-10 gap-x-1">
                {THEME.map(swatch)}
              </span>
              <span className="grid grid-cols-10 gap-x-1 gap-y-px">
                {THEME_SHADES.flat().map(swatch)}
              </span>
              {heading(t("compose.standard_colors"))}
              <span className="grid grid-cols-10 gap-x-1">
                {STANDARD.map(swatch)}
              </span>
            </>
          )}
          <button
            type="button"
            onMouseDown={(e) => e.preventDefault()}
            onClick={() => more.current?.click()}
            className="rounded-sm px-1 py-0.5 text-left text-xs text-foreground hover:bg-brand-subtle"
          >
            {t("compose.more_colors")}
          </button>
          <input
            ref={more}
            type="color"
            tabIndex={-1}
            aria-hidden
            defaultValue={current.startsWith("#") ? current : "#000000"}
            onChange={(e) => pick(e.target.value.toUpperCase())}
            className="sr-only"
          />
        </span>
      ) : null}
    </span>
  );
}

/** Outlook's Insert Table grid: hover to size it, click to put it in. */
function TablePicker({ t, onPick }) {
  const [open, setOpen] = useState(false);
  const [size, setSize] = useState([1, 1]);
  const box = useRef(null);
  useEffect(() => {
    if (!open) return undefined;
    const away = (e) => !box.current?.contains(e.target) && setOpen(false);
    document.addEventListener("mousedown", away);
    return () => document.removeEventListener("mousedown", away);
  }, [open]);

  return (
    <span ref={box} className="relative">
      <Tool
        icon={Table}
        label={t("compose.table")}
        onClick={() => setOpen((o) => !o)}
      />
      {open ? (
        <span className="absolute right-0 top-7 z-30 flex flex-col gap-1 rounded-md border border-border bg-surface p-2 shadow-lg">
          <span
            className="grid gap-0.5"
            style={{ gridTemplateColumns: `repeat(${GRID_COLS}, 1rem)` }}
          >
            {Array.from({ length: GRID_ROWS * GRID_COLS }, (_, i) => {
              const r = Math.floor(i / GRID_COLS) + 1;
              const c = (i % GRID_COLS) + 1;
              const on = r <= size[0] && c <= size[1];
              return (
                <button
                  key={i}
                  type="button"
                  aria-label={t("compose.table_size", { rows: r, cols: c })}
                  onMouseDown={(e) => e.preventDefault()}
                  onMouseEnter={() => setSize([r, c])}
                  onClick={() => {
                    setOpen(false);
                    onPick(r, c);
                  }}
                  className={`size-4 rounded-[2px] border ${on ? "border-brand bg-brand-subtle" : "border-border bg-surface"}`}
                />
              );
            })}
          </span>
          <span className="text-center text-xs text-foreground-muted">
            {t("compose.table_size", { rows: size[0], cols: size[1] })}
          </span>
        </span>
      ) : null}
    </span>
  );
}

/** A picture file as a data: URI, scaled down to 600 px wide (a GIF kept as it is, to keep its frames). */
async function pictureUri(file) {
  const raw = await new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result));
    reader.onerror = reject;
    reader.readAsDataURL(file);
  });
  if (file.type === "image/gif") return raw;
  const img = await new Promise((resolve, reject) => {
    const el = new Image();
    el.onload = () => resolve(el);
    el.onerror = reject;
    el.src = raw;
  });
  if (img.naturalWidth <= PICTURE_WIDTH && file.size <= 300 * 1024) return raw;
  const scale = Math.min(1, PICTURE_WIDTH / img.naturalWidth);
  const canvas = document.createElement("canvas");
  canvas.width = Math.round(img.naturalWidth * scale);
  canvas.height = Math.round(img.naturalHeight * scale);
  canvas.getContext("2d").drawImage(img, 0, 0, canvas.width, canvas.height);
  // A logo keeps its clear background (PNG); a photo becomes a JPEG.
  return file.type === "image/png"
    ? canvas.toDataURL("image/png")
    : canvas.toDataURL("image/jpeg", 0.85);
}

const iconButton =
  "rounded-sm p-1 text-foreground-muted hover:bg-brand-subtle hover:text-foreground";

/** One button of the bar; pressing it keeps the editor's selection. */
function Tool({ icon: Icon, label, onClick }) {
  return (
    <button
      type="button"
      title={label}
      aria-label={label}
      onMouseDown={(e) => e.preventDefault()}
      onClick={onClick}
      className={iconButton}
    >
      <Icon className="size-4" aria-hidden />
    </button>
  );
}
const pickClass =
  "h-6 rounded-sm border border-border bg-surface px-1 text-xs text-foreground";

/**
 * @param {{ editor: React.RefObject<HTMLElement>, onChange?: () => void, t: (key: string) => string, children?: React.ReactNode }} props
 *   children: anything shown at the bar's end (the signature picker, Attach in a new mail)
 */
function FormatBar({ editor, onChange, t, children }) {
  // A select or a colour picker takes the focus, and with it the selection: the last one inside the editor is kept.
  const saved = useRef(null);
  // The table cell the cursor is in, for the table tools.
  const [cell, setCell] = useState(null);
  useEffect(() => {
    const keep = () => {
      const sel = document.getSelection();
      if (!sel?.rangeCount || !editor.current?.contains(sel.anchorNode)) return;
      saved.current = sel.getRangeAt(0).cloneRange();
      const node =
        sel.anchorNode.nodeType === 1
          ? sel.anchorNode
          : sel.anchorNode.parentElement;
      const td = node?.closest("td, th");
      setCell(td && editor.current.contains(td) ? td : null);
    };
    document.addEventListener("selectionchange", keep);
    return () => document.removeEventListener("selectionchange", keep);
  }, [editor]);
  const picture = useRef(null);

  function restore() {
    const el = editor.current;
    if (!el) return false;
    el.focus();
    if (saved.current) {
      const sel = document.getSelection();
      sel.removeAllRanges();
      sel.addRange(saved.current);
    }
    return true;
  }
  function exec(command, value) {
    if (!restore()) return;
    document.execCommand("styleWithCSS", false, true);
    document.execCommand(command, false, value);
    onChange?.();
  }
  /** A paragraph style (Normal, Heading 1–3, Quote), its look written on the block so the mail shows it too. */
  function block(tag) {
    if (!restore()) return;
    document.execCommand(
      "formatBlock",
      false,
      tag === "blockquote" ? "blockquote" : `<${tag}>`,
    );
    const sel = document.getSelection();
    const node =
      sel?.anchorNode?.nodeType === 1
        ? sel.anchorNode
        : sel?.anchorNode?.parentElement;
    const el = node?.closest("p, h1, h2, h3, blockquote, div");
    if (el && editor.current?.contains(el) && el !== editor.current) {
      const look =
        STYLES.find(([x]) => x === el.tagName.toLowerCase())?.[2] ?? "";
      if (look) el.style.cssText = look;
      else el.removeAttribute("style");
    }
    onChange?.();
  }
  /** Font size in points: the browser knows only sizes 1–7, so size 7 is set and turned into the size asked for. */
  function size(pt) {
    if (!restore()) return;
    document.execCommand("styleWithCSS", false, false);
    document.execCommand("fontSize", false, "7");
    for (const font of editor.current.querySelectorAll('font[size="7"]')) {
      const span = document.createElement("span");
      span.style.fontSize = `${pt}pt`;
      span.append(...font.childNodes);
      font.replaceWith(span);
    }
    onChange?.();
  }
  async function addPicture(file) {
    if (!file || !PICTURE_TYPES.test(file.type)) return;
    try {
      const uri = await pictureUri(file);
      exec(
        "insertHTML",
        `<img src="${uri}" alt="" style="max-width:100%;height:auto">`,
      );
    } catch {
      window.alert(t("compose.picture_failed"));
    }
  }

  // ---- the table the cursor is in ----
  function tableEdit(change) {
    if (!cell?.isConnected) return setCell(null);
    const table = cell.closest("table");
    const row = cell.parentElement;
    const at = cell.cellIndex;
    const rows = [...table.rows];
    change({ table, row, at, rows });
    if (!table.rows.length || !table.rows[0].cells.length) table.remove();
    if (!table.isConnected || !cell.isConnected) setCell(null);
    onChange?.();
  }
  function cloneRow(row) {
    const copy = row.cloneNode(false);
    copy.append(...[...row.cells].map(emptyCell));
    return copy;
  }
  function addRow(below) {
    tableEdit(({ row }) =>
      below ? row.after(cloneRow(row)) : row.before(cloneRow(row)),
    );
  }
  function addColumn(right) {
    tableEdit(({ rows, at }) => {
      for (const r of rows) {
        const ref = r.cells[Math.min(at, r.cells.length - 1)];
        if (ref) right ? ref.after(emptyCell(ref)) : ref.before(emptyCell(ref));
      }
    });
  }
  const dropRow = () => tableEdit(({ row }) => row.remove());
  const dropColumn = () =>
    tableEdit(({ rows, at }) => rows.forEach((r) => r.cells[at]?.remove()));
  const dropTable = () => tableEdit(({ table }) => table.remove());
  function borders() {
    tableEdit(({ table }) => {
      const cells = [...table.querySelectorAll("td, th")];
      // By what shows: Chrome leaves style.borderStyle empty on cells it put in itself (user's test, 2026-12-21).
      const on = cells.some(
        (c) => getComputedStyle(c).borderTopStyle !== "none",
      );
      for (const c of cells) c.style.border = on ? "none" : BORDER;
    });
  }

  function addLink() {
    const url = window.prompt(t("compose.link_prompt"), "https://");
    if (url && /^(https?:|mailto:|tel:)/i.test(url)) exec("createLink", url);
  }
  const divider = <span className="mx-1 h-5 w-px bg-border" aria-hidden />;

  return (
    <div className="flex flex-wrap items-center gap-0.5 border-b border-border px-1.5 py-1">
      <style>{GUIDES}</style>
      <Tool
        icon={Undo2}
        label={t("compose.undo")}
        onClick={() => exec("undo")}
      />
      <Tool
        icon={Redo2}
        label={t("compose.redo")}
        onClick={() => exec("redo")}
      />
      {divider}
      <select
        aria-label={t("compose.style")}
        title={t("compose.style")}
        value=""
        onChange={(e) => e.target.value && block(e.target.value)}
        className={`${pickClass} w-24`}
      >
        <option value="">{t("compose.style")}</option>
        {STYLES.map(([tag, key]) => (
          <option key={tag} value={tag}>
            {t(`compose.${key}`)}
          </option>
        ))}
      </select>
      <select
        aria-label={t("compose.font")}
        title={t("compose.font")}
        value=""
        onChange={(e) => e.target.value && exec("fontName", e.target.value)}
        className={`${pickClass} w-28`}
      >
        <option value="">{t("compose.font")}</option>
        {FONTS.map((f) => (
          <option key={f} value={f} style={{ fontFamily: f }}>
            {f}
          </option>
        ))}
      </select>
      <select
        aria-label={t("compose.size")}
        title={t("compose.size")}
        value=""
        onChange={(e) => e.target.value && size(e.target.value)}
        className={`${pickClass} w-16`}
      >
        <option value="">{t("compose.size")}</option>
        {SIZES.map((s) => (
          <option key={s} value={s}>
            {s}
          </option>
        ))}
      </select>
      {divider}
      <Tool
        icon={Bold}
        label={t("compose.bold")}
        onClick={() => exec("bold")}
      />
      <Tool
        icon={Italic}
        label={t("compose.italic")}
        onClick={() => exec("italic")}
      />
      <Tool
        icon={Underline}
        label={t("compose.underline")}
        onClick={() => exec("underline")}
      />
      <Tool
        icon={Strikethrough}
        label={t("compose.strike")}
        onClick={() => exec("strikeThrough")}
      />
      <Tool
        icon={Superscript}
        label={t("compose.superscript")}
        onClick={() => exec("superscript")}
      />
      <Tool
        icon={Subscript}
        label={t("compose.subscript")}
        onClick={() => exec("subscript")}
      />
      <ColorMenu
        icon={Baseline}
        label={t("compose.color")}
        pickLabel={t("compose.color_pick")}
        first="#C00000"
        highlight={false}
        onPick={(c) => exec("foreColor", c)}
        t={t}
      />
      <ColorMenu
        icon={Highlighter}
        label={t("compose.highlight")}
        pickLabel={t("compose.highlight_pick")}
        first="#FFFF00"
        highlight
        onPick={(c) => exec("hiliteColor", c)}
        t={t}
      />
      {divider}
      <Tool
        icon={AlignLeft}
        label={t("compose.align_left")}
        onClick={() => exec("justifyLeft")}
      />
      <Tool
        icon={AlignCenter}
        label={t("compose.align_center")}
        onClick={() => exec("justifyCenter")}
      />
      <Tool
        icon={AlignRight}
        label={t("compose.align_right")}
        onClick={() => exec("justifyRight")}
      />
      <Tool
        icon={List}
        label={t("compose.bullets")}
        onClick={() => exec("insertUnorderedList")}
      />
      <Tool
        icon={ListOrdered}
        label={t("compose.numbers")}
        onClick={() => exec("insertOrderedList")}
      />
      <Tool
        icon={IndentDecrease}
        label={t("compose.outdent")}
        onClick={() => exec("outdent")}
      />
      <Tool
        icon={IndentIncrease}
        label={t("compose.indent")}
        onClick={() => exec("indent")}
      />
      {divider}
      <Tool icon={Link2} label={t("compose.link")} onClick={addLink} />
      <Tool
        icon={ImagePlus}
        label={t("compose.picture")}
        onClick={() => picture.current?.click()}
      />
      <TablePicker
        t={t}
        onPick={(r, c) => {
          exec("insertHTML", tableHtml(r, c));
          // Chrome drops the table's own style on the way in; it is put back (one line between cells, as Outlook draws them).
          for (const table of editor.current?.querySelectorAll("table") ?? []) {
            if (!table.style.borderCollapse)
              table.style.borderCollapse = "collapse";
            if (!table.hasAttribute("cellspacing"))
              table.setAttribute("cellspacing", "0");
          }
          onChange?.();
        }}
      />
      <Tool
        icon={Minus}
        label={t("compose.line")}
        onClick={() => exec("insertHorizontalRule")}
      />
      <Tool
        icon={Eraser}
        label={t("compose.clear")}
        onClick={() => exec("removeFormat")}
      />
      <input
        ref={picture}
        type="file"
        accept="image/png,image/jpeg,image/gif,image/webp"
        className="hidden"
        onChange={(e) => {
          addPicture(e.target.files?.[0]);
          e.target.value = "";
        }}
      />
      {children}
      {cell ? (
        <span className="flex w-full flex-wrap items-center gap-0.5 border-t border-border pt-1">
          <span className="px-1 text-xs font-semibold text-foreground-muted">
            {t("compose.table_tools")}
          </span>
          <Tool
            icon={BetweenHorizontalStart}
            label={t("compose.row_above")}
            onClick={() => addRow(false)}
          />
          <Tool
            icon={BetweenHorizontalEnd}
            label={t("compose.row_below")}
            onClick={() => addRow(true)}
          />
          <Tool
            icon={BetweenVerticalStart}
            label={t("compose.col_left")}
            onClick={() => addColumn(false)}
          />
          <Tool
            icon={BetweenVerticalEnd}
            label={t("compose.col_right")}
            onClick={() => addColumn(true)}
          />
          {divider}
          <Tool icon={Rows3} label={t("compose.del_row")} onClick={dropRow} />
          <Tool
            icon={Columns3}
            label={t("compose.del_col")}
            onClick={dropColumn}
          />
          <Tool
            icon={SquareDashed}
            label={t("compose.borders")}
            onClick={borders}
          />
          <ColorMenu
            icon={PaintBucket}
            label={t("compose.shading")}
            pickLabel={t("compose.shading_pick")}
            first="#DDEBF7"
            highlight={false}
            none={{ value: "transparent", label: t("compose.no_color") }}
            onPick={(c) =>
              tableEdit(() => {
                cell.style.backgroundColor = c === "transparent" ? "" : c;
              })
            }
            t={t}
          />
          <Tool
            icon={Grid2x2X}
            label={t("compose.del_table")}
            onClick={dropTable}
          />
        </span>
      ) : null}
    </div>
  );
}

// Picture size (user, 2026-12-21: "এডিটরে ছবির মাপ ছোট বড় করার ব্যবস্থা দাও"): a click on a picture frames it as
// Outlook does — a corner dragged makes it smaller or bigger, its shape kept — with Small / Medium / Large / Original
// and the width in pixels above it. The width goes into the mail both as a style and as width="…", the only one
// Outlook for Windows reads.
const PICTURE_SIZES = [
  ["pic_small", 120],
  ["pic_medium", 240],
  ["pic_large", 400],
];
const MIN_WIDTH = 16;

/** Where a picture sits: in line with the text, left or right with the text around it, or centred on its own line. */
function pictureAlign(img) {
  const where = img.getAttribute("align") || img.style.float;
  if (where === "left" || where === "right") return where;
  const linked = img.parentElement?.tagName === "A" ? img.parentElement : img;
  return linked.parentElement?.getAttribute("align") === "center" &&
    linked.parentElement.childNodes.length === 1
    ? "center"
    : "inline";
}

/**
 * Puts a picture left, centre, right or back in line. Left and right are written both as align="…" (Outlook for
 * Windows) and as float (everything else); centre is a line of its own, align="center" and text-align (both).
 */
function setPictureAlign(img, where) {
  const moving =
    img.parentElement?.tagName === "A" &&
    img.parentElement.childNodes.length === 1
      ? img.parentElement
      : img;
  const holder = moving.parentElement;
  if (
    holder?.tagName === "DIV" &&
    holder.getAttribute("align") === "center" &&
    holder.childNodes.length === 1
  )
    holder.replaceWith(moving);
  img.removeAttribute("align");
  img.style.float = "";
  img.style.margin = "";
  if (where === "left" || where === "right") {
    img.setAttribute("align", where);
    img.style.float = where;
    img.style.margin = where === "left" ? "0 12px 6px 0" : "0 0 6px 12px";
  } else if (where === "center") {
    const line = document.createElement("div");
    line.setAttribute("align", "center");
    line.style.textAlign = "center";
    moving.replaceWith(line);
    line.append(moving);
  }
}

function setWidth(img, width) {
  const w = Math.max(MIN_WIDTH, Math.round(width));
  img.style.width = `${w}px`;
  img.style.height = "auto";
  img.style.maxWidth = "100%";
  img.setAttribute("width", String(w));
  img.removeAttribute("height");
}

/** Where a picture is, inside the box the frame layer is placed in; null when it is gone or out of the editor's view. */
function measure(img, el, layerEl) {
  const parent = layerEl?.offsetParent;
  if (!img?.isConnected || !el || !parent) return null;
  const r = img.getBoundingClientRect();
  const view = el.getBoundingClientRect();
  if (r.bottom < view.top || r.top > view.bottom) return null;
  const p = parent.getBoundingClientRect();
  return {
    left: r.left - p.left + parent.scrollLeft,
    top: r.top - p.top + parent.scrollTop,
    width: r.width,
    height: r.height,
    roomAbove: r.top - view.top > 34,
  };
}

/**
 * Put beside the editor, inside the same positioned box: the frame, its handles and the picture's own small bar.
 * @param {{ editor: React.RefObject<HTMLElement>, onChange?: () => void, t: (key: string) => string }} props
 */
function PictureSizer({ editor, onChange, t }) {
  const [img, setImg] = useState(null);
  const [box, setBox] = useState(null);
  const [width, setWidthText] = useState("");
  const layer = useRef(null);

  /** The frame follows the picture: put where it is now, or nothing when it is gone or scrolled away. */
  const show = (picture) => {
    const b = measure(picture, editor.current, layer.current);
    setBox(b);
    if (b) setWidthText(String(Math.round(b.width)));
  };

  // A click on a picture picks it; a click anywhere else lets it go.
  useEffect(() => {
    const el = editor.current;
    if (!el) return undefined;
    const down = (e) => {
      if (layer.current?.contains(e.target)) return;
      setImg(
        e.target instanceof HTMLImageElement && el.contains(e.target)
          ? e.target
          : null,
      );
    };
    document.addEventListener("mousedown", down);
    return () => document.removeEventListener("mousedown", down);
  }, [editor]);
  // While one is picked: the frame moves with scrolling, typing and the window.
  useEffect(() => {
    const el = editor.current;
    if (!img || !el) return undefined;
    const moved = () => {
      const b = measure(img, el, layer.current);
      setBox(b);
      if (b) setWidthText(String(Math.round(b.width)));
    };
    queueMicrotask(moved);
    el.addEventListener("scroll", moved);
    el.addEventListener("input", moved);
    window.addEventListener("resize", moved);
    return () => {
      el.removeEventListener("scroll", moved);
      el.removeEventListener("input", moved);
      window.removeEventListener("resize", moved);
    };
  }, [img, editor]);

  function resize(w) {
    if (!img) return;
    setWidth(img, w);
    show(img);
    onChange?.();
  }
  /** A corner dragged: the width follows the mouse (a left corner the other way), the height keeps the shape. */
  function drag(e, side) {
    if (!img) return;
    e.preventDefault();
    const startX = e.clientX;
    const startW = img.getBoundingClientRect().width;
    const handle = e.currentTarget;
    handle.setPointerCapture(e.pointerId);
    const move = (ev) => {
      setWidth(img, startW + (ev.clientX - startX) * side);
      show(img);
    };
    const up = () => {
      handle.removeEventListener("pointermove", move);
      handle.removeEventListener("pointerup", up);
      onChange?.();
    };
    handle.addEventListener("pointermove", move);
    handle.addEventListener("pointerup", up);
  }

  const corner = (pos, side, cursor) => (
    <span
      title={t("compose.pic_drag")}
      onPointerDown={(e) => drag(e, side)}
      className={`pointer-events-auto absolute size-2.5 rounded-[2px] border border-brand bg-surface ${pos} ${cursor}`}
    />
  );
  const sizeButton =
    "rounded-sm px-1.5 py-0.5 text-[11px] text-foreground hover:bg-brand-subtle";

  return (
    <span
      ref={layer}
      className="pointer-events-none absolute left-0 top-0 z-20"
    >
      {img && box ? (
        <>
          <span
            className="absolute border border-brand"
            style={{
              left: box.left,
              top: box.top,
              width: box.width,
              height: box.height,
            }}
          >
            {corner("-left-1.5 -top-1.5", -1, "cursor-nwse-resize")}
            {corner("-right-1.5 -top-1.5", 1, "cursor-nesw-resize")}
            {corner("-left-1.5 -bottom-1.5", -1, "cursor-nesw-resize")}
            {corner("-right-1.5 -bottom-1.5", 1, "cursor-nwse-resize")}
          </span>
          <span
            className="pointer-events-auto absolute flex w-max items-center gap-0.5 rounded-md border border-border bg-surface px-1 py-0.5 shadow-md"
            style={{
              left: box.left,
              top: box.roomAbove ? box.top - 32 : box.top + box.height + 6,
            }}
            onMouseDown={(e) =>
              e.target.tagName !== "INPUT" && e.preventDefault()
            }
          >
            <span className="px-1 text-[11px] font-semibold text-foreground-muted">
              {t("compose.pic_tools")}
            </span>
            {PICTURE_SIZES.map(([key, w]) => (
              <button
                key={key}
                type="button"
                onClick={() => resize(w)}
                className={sizeButton}
              >
                {t(`compose.${key}`)}
              </button>
            ))}
            <button
              type="button"
              onClick={() => resize(img.naturalWidth || box.width)}
              className={sizeButton}
            >
              {t("compose.pic_original")}
            </button>
            <input
              type="number"
              min={MIN_WIDTH}
              max={2000}
              aria-label={t("compose.pic_width")}
              title={t("compose.pic_width")}
              value={width}
              onChange={(e) => {
                setWidthText(e.target.value);
                const n = Number(e.target.value);
                if (n >= MIN_WIDTH) resize(n);
              }}
              className="h-6 w-16 rounded-sm border border-border bg-surface px-1 text-xs text-foreground"
            />
            <span className="text-[11px] text-foreground-muted">px</span>
            <span className="mx-0.5 h-4 w-px bg-border" aria-hidden />
            {[
              ["inline", TextWrap, "pic_inline"],
              ["left", AlignLeft, "pic_left"],
              ["center", AlignCenter, "pic_center"],
              ["right", AlignRight, "pic_right"],
            ].map(([where, Icon, key]) => (
              <button
                key={where}
                type="button"
                title={t(`compose.${key}`)}
                aria-label={t(`compose.${key}`)}
                aria-pressed={pictureAlign(img) === where}
                onClick={() => {
                  setPictureAlign(img, where);
                  show(img);
                  onChange?.();
                }}
                className={`rounded-sm p-0.5 hover:bg-brand-subtle hover:text-foreground ${pictureAlign(img) === where ? "bg-brand-subtle text-brand" : "text-foreground-muted"}`}
              >
                <Icon className="size-3.5" aria-hidden />
              </button>
            ))}
            <span className="mx-0.5 h-4 w-px bg-border" aria-hidden />
            <button
              type="button"
              title={t("compose.pic_link")}
              aria-label={t("compose.pic_link")}
              onClick={() => {
                const link =
                  img.parentElement?.tagName === "A" ? img.parentElement : null;
                const url = window.prompt(
                  t("compose.pic_link_prompt"),
                  link?.getAttribute("href") ?? "https://",
                );
                if (url === null) return;
                if (!url.trim() || url.trim() === "https://") {
                  if (link) link.replaceWith(img);
                } else if (/^(https?:|mailto:|tel:)/i.test(url.trim())) {
                  if (link) link.setAttribute("href", url.trim());
                  else {
                    const a = document.createElement("a");
                    a.setAttribute("href", url.trim());
                    img.replaceWith(a);
                    a.append(img);
                  }
                }
                show(img);
                onChange?.();
              }}
              className={`rounded-sm p-0.5 hover:bg-brand-subtle hover:text-foreground ${img.parentElement?.tagName === "A" ? "bg-brand-subtle text-brand" : "text-foreground-muted"}`}
            >
              <Link2 className="size-3.5" aria-hidden />
            </button>
            <button
              type="button"
              title={t("compose.pic_alt")}
              aria-label={t("compose.pic_alt")}
              onClick={() => {
                const alt = window.prompt(
                  t("compose.pic_alt_prompt"),
                  img.getAttribute("alt") ?? "",
                );
                if (alt === null) return;
                img.setAttribute("alt", alt.trim());
                onChange?.();
              }}
              className="rounded-sm p-0.5 text-foreground-muted hover:bg-brand-subtle hover:text-foreground"
            >
              <Captions className="size-3.5" aria-hidden />
            </button>
            <button
              type="button"
              title={t("compose.pic_delete")}
              aria-label={t("compose.pic_delete")}
              onClick={() => {
                img.remove();
                setImg(null);
                onChange?.();
              }}
              className="rounded-sm p-0.5 text-foreground-muted hover:bg-brand-subtle hover:text-foreground"
            >
              <Trash2 className="size-3.5" aria-hidden />
            </button>
          </span>
        </>
      ) : null}
    </span>
  );
}

/**
 * A small editor of its own (a signature): the bar and the page under it. Not controlled — the HTML is set once
 * per `id`, so typing never moves the cursor; every change goes out through onChange.
 */
function RichBox({ id, html, onChange, t, placeholder }) {
  const box = useRef(null);
  useEffect(() => {
    if (box.current) box.current.innerHTML = html ?? "";
    // eslint-disable-next-line react-hooks/exhaustive-deps -- set when another signature is opened, not on each keystroke
  }, [id]);
  const changed = () => onChange(box.current?.innerHTML ?? "");

  return (
    <div className="relative rounded-md border border-border bg-surface font-normal">
      <FormatBar editor={box} onChange={changed} t={t} />
      <PictureSizer editor={box} onChange={changed} t={t} />
      <div
        ref={box}
        contentEditable
        suppressContentEditableWarning
        role="textbox"
        aria-multiline="true"
        aria-label={t("sig.text")}
        spellCheck
        data-placeholder={placeholder}
        onInput={changed}
        onPaste={(e) => {
          const file = [...(e.clipboardData?.files ?? [])].find((f) =>
            PICTURE_TYPES.test(f.type),
          );
          if (!file) return;
          e.preventDefault();
          pictureUri(file).then((uri) => {
            box.current?.focus();
            document.execCommand(
              "insertHTML",
              false,
              `<img src="${uri}" alt="" style="max-width:100%;height:auto">`,
            );
            changed();
          });
        }}
        className="mail-edit max-h-80 min-h-40 overflow-y-auto px-3 py-2 text-sm leading-normal text-foreground outline-none empty:before:text-foreground-muted empty:before:content-[attr(data-placeholder)] [&_a]:text-brand [&_a]:underline [&_ol]:list-decimal [&_ol]:pl-6 [&_ul]:list-disc [&_ul]:pl-6"
        style={{ fontFamily: "Calibri, 'Segoe UI', 'Anek Bangla', sans-serif" }}
      />
    </div>
  );
}

export { FormatBar, PictureSizer, RichBox, pictureUri, PICTURE_TYPES };
