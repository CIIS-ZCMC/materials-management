# Next session: real reference data

Last updated: 2026-12-27. Update this file at the end of every part.

## Paste this into a new chat
> Read `docs/CONTEXT.md`, `docs/PROGRESS.md`, `docs/NEXT-SESSION.md` and `docs/REFERENCE-IMPORT.md`, then build R.3 only and stop so I can test.

**Attach:** a fresh project zip (tracked files only), the reference workbook (`.xlsx`), and `supplier-choices.csv`. For R.5, also attach the hospital order PDF.

## Done
- R.1: categories (33) and units (81).
- R.2: items (10,371 imported; 48 rows skipped: 22 long names, 19 with no unit, 7 duplicates).

## Next: R.3 suppliers
- Source: the `Supplier` column of the `Supplier` sheet. Names only; do not invent address, TIN or contact.
- Do not use the hidden `suppliers` sheet (it includes donors).
- Follow `supplier-choices.csv`: skip the two donors, merge the two spellings of one supplier. The spelling to keep (the one with a space) is assumed; confirm it.
- Keep one copy of each name listed twice.
- Extend `php artisan mms:import-reference` with `suppliers.csv`: dry run, safe to run twice, skipped rows with reasons, Pest tests with made-up names.
- Expected result: about 544 suppliers (verify).

## After that
| Part | What | Notes |
|---|---|---|
| R.4 | Searchable supplier box on the PO form | It is a plain dropdown now |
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
