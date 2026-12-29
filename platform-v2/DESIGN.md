# EN interface

Use Vazirmatn from the local font package with weights 400, 500, 700, 800 and 900. Keep financial figures tabular. Isolate numbers, dates and identifiers with bidi markup. Use logical spacing and align labels to the start of the line.

## Color roles

The accounting implementation lives in `packages/ui/ledger.css`. The top-level theme follows the stored light, dark or system preference. Set the resolved theme before painting. Bind component libraries to the same roles.

| Role | Light | Dark |
| --- | --- | --- |
| Navigation | #061943 | #040A1A |
| Header gradient start | #0B2459 | #0A1736 |
| Muted navigation text | #A9B5D0 | #8D9AB8 |
| Workspace | #EEF1F6 | #070E20 |
| Card | #FFFFFF | #0F1A33 |
| Secondary surface | #F6F8FB | #0C152B |
| Body text | #16203A | #E3E8F2 |
| Heading | #061943 | #F2F5FB |
| Muted text | #5D6779 | #9AA6BF |
| Divider and subtle divider | #DCE2EC / #EBEFF5 | #22304F / #1A2643 |
| Primary background and text | #F15A25 / #061943 | #FF7240 / #061943 |
| Secondary background and text | #061943 / #FFFFFF | #E3E8F2 / #061943 |
| Field and outline | #FFFFFF / #C9D1DF | #0B1429 / #2E3D60 |
| Information | #E6EEFF / #1D46A8 | #162A55 / #A8C2FF |
| Warning | #FFF1CF / #7A4F00 | #3A2D10 / #FFD27A |
| Success | #DFF3E6 / #17663A | #102E1E / #86DBA2 |
| Error | #FDE6E1 / #A3261A | #3A1717 / #FFA192 |
| Neutral | #ECEFF4 / #4C5670 | #1B243A / #C1C8D6 |

## Workspace

- Fix the 232 px navigation panel to the inline start. Give it independent scrolling. Mark the current link with a dot and a translucent background. Keep account controls at the bottom.
- Place breadcrumbs and utilities above a single 28 px heavy heading. Use a dotted navy gradient and overlap the content by 64 px. Leave 28 px on either side of the content.
- Use 14 px corners, a thin divider and a soft shadow on cards. Headers are at least 56 px tall. Use the secondary surface for footers. Lay out four summary cards with 14 px gaps. Use navy and an orange icon for the first.
- Use 44 px controls with 10 px corners and 13 px labels. Show a red border, a 3 px ring and an explanation for invalid values. Keep a visible focus outline. Pair status colors with text.
- Preserve dense accounting rows, keyboard navigation and a sticky document total with save actions. Keep the table header visible when scrolling. Use white paper for printing.
- On phones, move navigation into a drawer, use two summary columns, stack content and show sales as compact cards. Keep primary actions within reach. Test at 375, 1280 and 1920 px in both themes.
- Keep EN branding and local assets. Preserve prominent photography in the storefront and support both reading directions.
