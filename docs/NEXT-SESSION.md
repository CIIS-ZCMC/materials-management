# Next session: real reference data

Last updated: 2026-12-28. Update this file at the end of every part.

## Paste this into a new chat
> Read `docs/CONTEXT.md`, `docs/PROGRESS.md`, `docs/NEXT-SESSION.md` and `docs/REFERENCE-IMPORT.md`, then build R.6 only and stop so I can test.

**Attach:** a fresh project zip (tracked files only), the reference workbook (`.xlsx`), and the latest private data zip. For R.5, also attach the hospital order PDF.

## Done
- R.1: categories (33) and units (81).
- R.3: suppliers (544 imported; 5 rows skipped).
- R.2: items (10,371 imported; 48 rows skipped: 22 long names, 19 with no unit, 7 duplicates).

## Check first: R.5
- `/inspectors` screen (Encoder account, DUMMY-0004) and the import of 86 names.

## Next: R.6
- Inspector dropdown on Record and Edit Delivery. Old names stay on their own delivery. End-user stays typed.

## After that
| Part | What | Notes |
|---|---|---|
| R.5 | Inspector list: table, screen, import | 87 entries, 86 people. Editable with `delivery.encode`. Position blank where the order gives none; keep area. The order's two-year term ends about January 7, 2027 |
| R.6 | Inspector dropdown on Record and Edit Delivery | Old names stay on their own delivery. End-user stays typed |

## Still open, not part of this task
- Server accepts a future DV date, payment date and OR date.
- 4.8j part 2 (page order).
- Fix the 48 skipped item rows when convenient (edit `items.csv`, run the import again).

## Working rules
- Real data stays out of Git, including real names in docs and tests.
- No folder paths in commands or docs; PowerShell is already open in the project root.
- Deliver only new and changed files, one part at a time.
