# DESIGN.md — «دفتر سنگ» (Stone Ledger)

One visual language for three surfaces: the public site, the site admin, the accounting app.
Idea: a stone merchant's ledger. Travertine paper, navy ink, a brass double rule under every total,
orange only where someone must act. Dense and calm; no decoration that does not carry information.

## Color (roles, not decoration)
| Token | Hex | Role |
|---|---|---|
| ink | #0b2147 | Text, top bars, primary headings, selected nav |
| ink-2 | #33466b | Secondary text |
| ink-3 | #66748f | Hints, captions (AA on paper: 4.9:1) |
| stone | #e6e6e1 | App ground (admin, accounting) |
| travertine | #f6f3ee | Public-site ground |
| paper | #fcfcfb | Cards, tables, inputs |
| rule | #cfcfc7 / soft #e3e3dc | All borders and table lines |
| act | #ff5a1f | The ONE primary action per view, focus ring, active marker |
| act-ink | #b83a07 | Orange used as text (AA on paper) |
| brass | #a87b1c | Totals, double rule, price emphasis, gold accents on the site |
| plus | #2c6a4d | Credit, in-stock, success |
| minus | #b3261e | Debit, overdue, error, destructive |
| wait | #8a6100 | Pending, warning |

Text on ink and on act is white; white on act (#ff5a1f) is only for 14px+ bold text and buttons.

## Type
- Vazirmatn only (no second family). Weights 400, 500, 700, 800.
- Scale (px): 12 caption · 13.5 dense body (accounting/admin) · 15 body (site) · 17 lead · 20 h3 · 26 h2 · 34-44 h1 (site hero only).
- Numbers: tabular figures everywhere; money right-aligned (logical end), never wrapped.
- Line height 1.55 body, 1.25 headings. No letter-spacing.

## Spacing and shape
- 4px base: 4 · 8 · 12 · 16 · 24 · 40 · 64.
- Dense surfaces use 8/12 row padding; the site uses 24/40/64 between sections.
- Corners: 3px for controls, cards and tables; 2px for chips and kbd; 999px only for the round avatar. No 16px+ rounded cards.
- Borders: 1px rule. Shadows: none on cards; one soft shadow (0 8px 24px #0b214726) only for floating layers (menus, drawers, modals).
- Brass double rule (3px double brass) closes every total row and sits under site section headings.

## Components and states
- **Button**: primary = act fill, white text; secondary = paper fill, ink text, 1px rule; quiet = no border. Height 32 (dense) / 44 (site, touch). States: hover (darker fill / stone fill), focus (2px act ring, 2px offset), active (1px down), disabled (50% opacity, no pointer), loading (spinner, width kept).
- **Field**: paper fill, 1px rule, 3px corners, label above (12px, ink-2). States: focus (act border + ring), error (minus border + message under it), disabled (stone fill), read-only (no border, ink text). Numeric fields are left-to-right and right-aligned.
- **Card/panel**: paper, 1px rule, header with 1px rule below; no shadow.
- **Table/list**: sticky header on stone-2, 1px soft row rules, zebra off, hover row = stone tint, selected row = act-tint left marker, totals row = brass double rule above. Empty state says what to do next.
- **Menu / rail / drawer**: paper, 1px rule, floating shadow; current item = ink fill + act marker; keyboard focus always visible.
- **Badge**: 2px corners, tinted fill + same-hue text (plus / minus / wait / ink). Never colour alone: always a word.
- **Alert**: left 3px colored bar + text, paper fill.
- **Public product card**: image 4:3 on stone, name, one-line facts, brass price line; whole card is one link; hover lifts border to ink.

## Layout
- Admin/accounting: 46px ink top bar with 3px act underline, narrow icon rail, content max 1480px.
- Site: ink top bar with logo and search, travertine body, 1280px container, mobile bottom nav kept.

## Never
1. Never gradients, glass blur, big shadows, pill buttons or rounded-3xl cards.
2. Never orange for more than one primary action per view, and never as decoration.
3. Never colour as the only signal (status needs a word/icon), and never hide keyboard focus.

## Accounting rules
Dense rows, keyboard first (shortcuts shown with kbd), financial logic untouched — styling only.
