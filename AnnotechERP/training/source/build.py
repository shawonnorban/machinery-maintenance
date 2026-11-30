"""Builds the two training flow charts (Order Summary, Pre-Budget) as one HTML file, a page each (A4 landscape)."""
import html
import os

W, H = 1123, 794
ROLE = {
    'merch': ('#dbeafe', '#2563eb', 'Merchandiser'),
    'store': ('#dcfce7', '#16a34a', 'Store'),
    'approver': ('#ffedd5', '#ea580c', 'Approver'),
    'admin': ('#f1f5f9', '#64748b', 'Admin'),
    'system': ('#ccfbf1', '#0d9488', 'System'),
    'note': ('#fef9c3', '#ca8a04', 'Note'),
}


def box(x, y, w, h, title, sub, role, who=None):
    bg, bd, _ = ROLE[role]
    tag = f'<div class="who" style="color:{bd}">{html.escape(who)}</div>' if who else ''
    return (f'<div class="box" style="left:{x}px;top:{y}px;width:{w}px;height:{h}px;background:{bg};border-color:{bd}">'
            f'{tag}<div class="t">{html.escape(title)}</div><div class="s">{html.escape(sub)}</div></div>')


def line(points, dashed=False, color='#334155', head=True):
    d = ' '.join(f'{"M" if i == 0 else "L"}{x},{y}' for i, (x, y) in enumerate(points))
    dash = ' stroke-dasharray="7 5"' if dashed else ''
    marker = ' marker-end="url(#arrow)"' if head else ''
    return f'<path d="{d}" fill="none" stroke="{color}" stroke-width="2"{dash}{marker}/>'


def label(x, y, text, color='#475569', anchor='start'):
    return f'<text x="{x}" y="{y}" fill="{color}" font-size="12.5" font-style="italic" text-anchor="{anchor}">{html.escape(text)}</text>'


def legend(x, y, roles):
    out = f'<div class="legend" style="left:{x}px;top:{y}px">'
    for r in roles:
        bg, bd, name = ROLE[r]
        out += f'<span><i style="background:{bg};border-color:{bd}"></i>{name}</span>'
    return out + '</div>'


def page(title, boxes, paths, extra=''):
    svg = (f'<svg class="lines" width="{W}" height="{H}"><defs><marker id="arrow" markerWidth="10" markerHeight="10" refX="9" refY="5" '
           f'orient="auto"><path d="M0,0 L10,5 L0,10 z" fill="#334155"/></marker></defs>{"".join(paths)}</svg>')
    return f'<section class="page"><h1>{html.escape(title)}</h1>{svg}{"".join(boxes)}{extra}<div class="foot">Annotech ERP · Merchandising training</div></section>'


# ── Order Summary ──────────────────────────────────────────────────
X, BW, BH = 80, 300, 66
cx = X + BW // 2
os_boxes = [
    box(X, 100, BW, BH, 'Create New (Order)', 'Own buyer · Job No · all mandatory fields (*)', 'merch', 'Merchandiser'),
    box(X, 214, BW, BH, 'View All', 'Filter · Bulk Edit · Copy · Excel · Print', 'merch', 'Merchandiser'),
    box(X, 328, BW, BH, 'Update Order', 'Dates · status · shipment progress', 'merch', 'Merchandiser'),
    box(X, 442, BW, BH, 'Reports & Dashboard', 'LDD Pending · RFI Pending · Buyer Month Wise', 'merch', 'Merchandiser'),
    box(X, 556, BW, BH, 'Add Requisition (Pre-Budget)', 'From the order · Knit / Woven', 'merch', 'Merchandiser'),
    box(480, 200, 270, 94, 'Re-Order', 'Same style ordered again: tick the old order → Re-Order · new JOB No · fill PO, quantity and dates', 'merch', 'Merchandiser'),
    box(480, 328, 250, BH, 'Team Notified', 'In-app notice + mail to the buyer’s team', 'system', 'System'),
    box(480, 556, 250, BH, 'Pre-Budget Work Flow', 'Continues on the next page', 'system'),
    box(800, 214, 270, 112, 'Rebudget', 'After the budget is sent for approval or approved, changing Qty, PAC or FOB needs the Merchandising Head — the budget is cancelled and budgeted again.', 'approver', 'Merchandising Head'),
    box(800, 370, 270, 118, 'Remember', 'You see and save only your own buyers’ orders. An order is not saved until every mandatory field (marked *) is filled. Deleting needs the Merchandising Head.', 'note'),
]
os_paths = [line([(cx, y + BH), (cx, y + 114)]) for y in (100, 214, 328, 442)]
os_paths += [line([(X + BW, 361), (480, 361)]), line([(X + BW, 589), (480, 589)]), line([(X + BW, 247), (480, 247)], dashed=True, color='#2563eb')]
# A Re-Order's requisition: copied from the approved budget (on the next page).
os_paths += [line([(750, 270), (775, 270), (775, 640), (230, 640), (230, 622)], dashed=True, color='#2563eb'),
             label(785, 600, 'Re-Order →', '#2563eb'), label(785, 616, 'Copy as Re-Order', '#2563eb')]
page1 = page('Order Summary Work Flow', os_boxes, os_paths, legend(800, 540, ['merch', 'approver', 'system']))

# ── Pre-Budget ─────────────────────────────────────────────────────
PX, PW = 60, 270
pc = PX + PW // 2
pb_boxes = [
    box(PX, 88, PW, 60, 'Add Requisition', 'From an Order Summary order · Knit / Woven', 'merch', 'Merchandiser'),
    box(PX, 178, PW, 60, 'Complete Requisition', 'Draft → Complete', 'merch', 'Merchandiser'),
    box(PX, 268, PW, 72, 'Create Budget', 'One buyer’s completed requisitions · yarn / fabric lines · supplier prices · PI Qty', 'merch', 'Merchandiser'),
    box(60, 392, 270, 66, 'Knit / Dying Costing', 'Knitting, dyeing, YD, AOP rates · CM per dozen', 'merch', 'Merchandiser'),
    box(380, 392, 270, 66, 'Stock Yarn Use', 'Stock lots used, or “No stock”', 'store', 'Store'),
    box(700, 392, 270, 66, 'Accessories BOM', 'A final BOM for every style', 'merch', 'Merchandiser'),
    box(PX, 510, PW, 60, 'Finalize Budget', 'All three above done', 'merch', 'Merchandiser'),
    box(60, 622, 220, 62, 'Approval L1', 'Merchandising Head', 'approver', 'Approver'),
    box(320, 622, 220, 62, 'Approval L2', 'CFO', 'approver', 'Approver'),
    box(580, 622, 220, 62, 'Approval L3', 'MD', 'approver', 'Approver'),
    box(845, 614, 240, 78, 'Approved Budget', 'Budget Overview · prints · reports (counted as Approved)', 'system', 'System'),
    box(420, 128, 600, 118, 'Re-Order (same style again after approval)',
        'Order Summary → View All → Re-Order (new JOB No) → Add Requisition: pick the order → “Copy as Re-Order” → '
        'Create Budget: a new budget “Re-Order of PB-…” with supplier prices, Knit/Dying rates, CM and BOMs (draft) copied. '
        'Answer Stock again, Complete the costing, make the BOMs final → Finalize → Head → CFO → MD. The approved budget stays as it was.', 'note'),
]
pb_paths = [line([(pc, 148), (pc, 178)]), line([(pc, 238), (pc, 268)])]
# Create Budget → the three tasks.
pb_paths += [line([(pc, 340), (pc, 392)]), line([(pc, 366), (515, 366), (515, 392)]), line([(515, 366), (835, 366), (835, 392)])]
# The three tasks → Finalize.
pb_paths += [line([(195, 458), (195, 510)], head=True), line([(515, 458), (515, 484), (195, 484)], head=False), line([(835, 458), (835, 484), (515, 484)], head=False)]
# Finalize → L1 → L2 → L3 → Approved.
pb_paths += [line([(170, 570), (170, 622)]), line([(280, 653), (320, 653)]), line([(540, 653), (580, 653)]), line([(800, 653), (845, 653)])]
# Return / reject back to the merchandiser; revise back to a new draft.
pb_paths += [line([(430, 622), (430, 540), (330, 540)], dashed=True, color='#dc2626'),
             label(440, 590, 'Return / Reject → fix and finalize again', '#dc2626'),
             line([(1040, 614), (1040, 304), (330, 304)], dashed=True, color='#7c3aed'),
             label(1030, 520, 'Revise → new', '#7c3aed', 'end'), label(1030, 536, 'version (-R1)', '#7c3aed', 'end')]
# Re-Order starts again at Add Requisition.
pb_paths += [line([(420, 187), (375, 187), (375, 118), (330, 118)], dashed=True, color='#ca8a04')]
page2 = page('Pre-Budget Work Flow', pb_boxes, pb_paths, legend(420, 92, ['merch', 'store', 'approver', 'system']))

css = """
@page { size: A4 landscape; margin: 0; }
* { box-sizing: border-box; }
body { margin: 0; font-family: 'Segoe UI', Arial, sans-serif; color: #0f172a; background: #fff; }
.page { position: relative; width: 1123px; height: 794px; overflow: hidden; page-break-after: always; background: #fff; }
.page:last-child { page-break-after: auto; }
h1 { position: absolute; left: 60px; top: 22px; margin: 0; font-size: 30px; font-weight: 600; text-decoration: underline; text-underline-offset: 6px; }
.lines { position: absolute; left: 0; top: 0; }
.box { position: absolute; border: 2px solid; border-radius: 10px; padding: 6px 10px; display: flex; flex-direction: column; justify-content: center; text-align: center; box-shadow: 0 1px 2px rgba(15,23,42,.08); }
.box .who { font-size: 10px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
.box .t { font-size: 15px; font-weight: 700; line-height: 1.2; }
.box .s { font-size: 11.5px; color: #334155; line-height: 1.3; margin-top: 2px; }
.legend { position: absolute; display: flex; gap: 14px; font-size: 12px; color: #334155; }
.legend span { display: inline-flex; align-items: center; gap: 6px; }
.legend i { display: inline-block; width: 16px; height: 12px; border: 2px solid; border-radius: 3px; }
.foot { position: absolute; right: 40px; bottom: 18px; font-size: 11px; color: #94a3b8; }
"""
out = os.path.join(os.path.dirname(__file__), 'flow.html')
open(out, 'w', encoding='utf-8').write(f'<!doctype html><html><head><meta charset="utf-8"><title>Merchandising Work Flow</title><style>{css}</style></head><body>{page1}{page2}</body></html>')
print(out)
