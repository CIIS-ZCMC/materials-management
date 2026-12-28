# Next session: real reference data

Last updated: 2026-12-28. Update this file at the end of every part.

## Paste this into a new chat
> Read `docs/CONTEXT.md`, `docs/PROGRESS.md` and `docs/NEXT-SESSION.md`. The reference data task is built; help me with the items under "Still open", one at a time, evaluation first.

**Attach:** a fresh project zip (tracked files only).

## Done
- R.1 to R.3: categories, units, items, suppliers imported.
- R.4: searchable supplier box; catalog item box loads more on scroll.
- R.5: inspector list (86 people).
- R.6: inspector dropdown on deliveries. Done: tests and browser check passed.
- Future DV date, payment date and OR date are refused, with the message shown while typing (decision 87). Done: 91 DV tests passed, checked in the browser on Generate DV.
- Inspector access for other users (`inspectors.manage`) and the "Directory" sidebar group (decision 89). Browser check: working.
- Signed IAR Transmittal upload (decision 90). Browser check: working.
- Retention voucher: ask Accounting which pages are printed at payment and which at release.
- The pool's two-year term ends about January 7, 2027: update the list when the new order comes.

## Still open, not part of this task
- Ask the MMS Head about the page order (decision 88). Step 4.8j part 2 itself is done.
- Fix the 48 skipped item rows when convenient (edit `items.csv`, run the import again).

## Working rules
- Real data stays out of Git, including real names in docs and tests.
- No folder paths in commands or docs; PowerShell is already open in the project root.
- Deliver only new and changed files, one part at a time.
