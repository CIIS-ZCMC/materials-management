# Next session: what to do next

Last updated: 2026-12-31. Update this file at the end of every part.

## Paste this into a new chat
> Read `docs/CONTEXT.md`, `docs/PROGRESS.md`, `docs/NEXT-SESSION.md` and `docs/MMS-Revision-Notes.md`. Help me with the next item under "Next steps", one at a time, evaluation first.

**Attach:** a fresh project zip (tracked files only).

## Recently done
- Inspector access (`inspectors.manage`) and the "Directory" sidebar group (decision 89).
- Signed IAR Transmittal upload (decision 90); clearer payment review confirmation.
- 60-day payment monitoring on the Dashboard (decision 91).
- Supplier performance evaluation (decision 92, provisional), with search, filters and sorting.
- Demo seeder on the imported data (see `REFERENCE-IMPORT.md`, "Demo data").
- Handover, receipt, payment, closing and return/reopen tested by the user.

## Next steps
1. **Supplier performance evaluation** is built as provisional (decision 92) and works in the browser. Confirm with Ma'am Yara and change `config/supplier_evaluation.php`:
   - Per period (as built) or per PO? Who evaluates?
   - Quality: "at least 70% within" (25%) and "at least 30% out" (15%) overlap.
   - Timeliness: how "at least 50% on time" relates to "at least 30% non-performance".
   - Service: (b) and (c) both include day 14.
   - "Conforme" says Constructor's representative: the app prints Supplier's.
   - After confirmation: show each supplier's latest rating in the Dashboard "Low-performing suppliers" card.
2. **Procurement modes.** The office sheet has 21 choices, the app has 3. Ask Procurement whether the RA 9184 section names are still to be used (RA 12009 revised that law) and which checklist each mode takes. Old PO values and both `mode_map` blocks must be handled.
3. **Retention voucher.** Ask Accounting: which pages are printed at payment, and which at release? Also report the workbook's "1%" label on the transfer page for items that take 5%.
4. **Performance per office** (Reports). Decide what "office" means.

## To confirm with the MMS
- Payment warning from day 45.
- Page order of the combined file (decision 88).
- Required papers list, before turning on `MMS_REQUIRE_PAPERS_TO_SUBMIT`.

## Later
- Phases 8.4 (clean-up), 9.2 and 9.3 (archive, legacy import), 10 to 13 (testing, email, deployment, integrations).
- Before real use: a database backup routine, DPU clearance for the handover photo.
- The inspector pool's two-year term ends about January 7, 2027: update the list when the new order comes.
- Fix the 48 skipped item rows when convenient.

## Working rules
- Real data stays out of Git, including real names in docs and tests.
- PowerShell is already open in the project root.
- Deliver only new and changed files, one part at a time.
