# Step 7.2b: print the DV and the IAR Transmittal, send to Finance processing

Written 2026-12-06 WITHOUT PHP in the writing session (no `php`, no `vendor`). Nothing was run or linted; PHP files were only bracket-checked.
The edited files are full copies of the versions in your relevant_files.zip: if you changed any of them since, merge by hand.

## 1. Copy, then run
1. Copy the folders of this package over the project (same paths). 19 files are EDITED, 8 are NEW (lists in section 5).
2. `php artisan migrate`   (one migration: 4 nullable columns on `disbursement_vouchers`)
3. `php artisan test --filter=DvPrintTest`, then the full suite. Expected: the 3 known failures only.
4. `npm run build` (or `npm run dev`), then open a DV, press Print DV.
5. Optional `.env`: `MMS_DV_PRINT_PAPER=bond` for long bond (default a4).

Tests likely to need a small fix in the first run (tests written blind): `DvPrintTest` (the "no longer passes" cases change a delivery to
`for_uploading` and expect the readiness check to fail; the RETURN case uses `travelTo`), and `DashboardTest` (placeholders 4 -> 3).

## 2. What it does
- `GET dv-finance/vouchers/{voucher}/print` (`?download=1`): the DV, form ZCMC-F-ACCTG-01 Rev. 1, A4, one page. A DRAFT DV is stamped
  `printed_at` and joins the transmittal of the day (one per day; never twice; remark RETURN when the DV had already gone to Finance).
  A DV past draft can be reprinted for the files; nothing changes.
- `GET dv-finance/transmittals/{transmittal}/print`: the IAR Transmittal, form ZCMC-F-MM-35 Rev. 1. Own pagination; heading, date and
  "Received By" repeat on every page. Voided DVs are left out.
- `POST dv-finance/vouchers/{voucher}/send`: Draft -> For Finance processing. Needs: printed, not edited since, review still passes
  (checked again under the locks). Sets `sent_to_finance_at`, `sent_by`, `coa_email_pending_at` (the pending notice for the COA email;
  no email is sent), writes audit `dv_sent_to_finance`, dispatches `DvSentToFinanceProcessing` after the commit (no listener).
- Editing a DV clears `printed_at` (audit extra `print_cleared`).
- No new permission: `dv.prepare` (Policy `print`, `send`, `printTransmittal`). Nothing is stored: the PDF is made on every call.
- Dashboard widget "Pending DVs" (placeholder removed from config/dashboard.php): not printed / printed, ready to send / waiting for Finance.
- "Your next step": new step `send_dv` on the PO page for a printed draft DV (one case, one test). 9.1c passes 2 and 3 are NOT done.

## 3. Assumptions to confirm (all easy to change)
1. A. Requisitioner/End-User prints the end-user typed on the deliveries only when every delivery of the DV names the same person.
2. Transmittal AMOUNT is the DV gross (workbook amounts are round numbers).
3. Amount in words uses AmountInWords ("... and 57/100 Cents Only"); the workbook says "... Fifty Seven Cents."
4. Readiness is re-checked at print time only while the DV is Draft.
5. The transmittal title "IAR TRANSMITTAL" and the letterhead (same four header lines and two seals as the other forms) are my choice:
   in the workbook the heading is a header picture, not text.
6. The footer line keeps the form's own spelling "(Adopted from Goverment Accounting Manual : Appendix 32)".
7. Printed EMPTY by design: "f." Certificate of Availability of Funds, B. Accounting Entry, the ticks of C, all signatures and dates,
   E. Receipt of Payee, JEV No. Responsibility Center and MFO/PAP print only what was typed on the DV.
8. The workbook variants "RETENTION" (the retention amount itself) and "For TRANSFER" are not DVs of this system; not printed.
9. More than 5 deduction rows are cut (audit shows a warning); `mms.dv.print.deduction_lines`.

## 4. Check by eye on the first print (layout numbers are in `DvForm` and `TransmittalForm`, tuned from the workbook, never rendered)
- DV: nothing overlaps; the particulars, a. to f. and the "LESS" lines fit; C and D boxes; footer reads ZCMC-F-ACCTG-01 / Rev. 1 / August 1, 2016.
- Transmittal: 5 columns, long supplier names wrap, page 2 repeats the headings. Compare with the workbook sheet "Transmital".

## 5. Files
NEW: app/Events/DvSentToFinanceProcessing.php, app/Http/Controllers/DvPrintController.php, app/Services/DvPrintService.php,
app/Support/DvPrintRule.php, app/Support/Print/DvForm.php, app/Support/Print/TransmittalForm.php,
database/migrations/2026_12_06_100000_add_print_and_send_columns_to_disbursement_vouchers.php, tests/Feature/DvPrintTest.php
EDITED: DisbursementVoucherController, PurchaseOrderController (journey dv `printed`, fact `dv_printed`), DisbursementVoucher model,
DisbursementVoucherPolicy, DashboardRepository, DashboardService, DisbursementVoucherService (update clears print, detail keys, sendToFinance),
DvRule (sendBlockReason), NextStepRule, config/dashboard.php, config/mms.php (dv.print, audit labels), dashboard types/widgets/page,
vouchers/show.tsx, vouchers/transmittals.tsx, routes/web.php, DashboardTest, NextStepRuleTest.

---------------------------------------------------------------------------------------------------
## PASTE BLOCKS (nothing was rewritten)

### PROGRESS.md: summary line
- 7.2b DONE (written 2026-12-06, tests pending): print the DV (ZCMC-F-ACCTG-01) and the IAR Transmittal (ZCMC-F-MM-35) with dompdf, DV joins the
  day's transmittal when printed (RETURN remark for a returned DV), "Send to Finance processing" (printed, unedited, review still passes),
  event DvSentToFinanceProcessing + COA email pending notice (column), dashboard widget "Pending DVs", NextStepRule step `send_dv`.
  1 migration (4 columns), no new permission.

### PROGRESS.md: Step 7.2b checks
- [ ] migrate runs; DvPrintTest and the full suite pass (3 known failures only)
- [ ] Print DV opens a one-page A4 PDF; the DV shows "Printed ..." and appears on /dv-finance/transmittals
- [ ] Printing the same DV again does not add a second row; a second DV the same day joins the same transmittal
- [ ] Edit a printed DV: "Not printed yet" again and Send is hidden until it is printed again
- [ ] Send: confirm dialog, status For Finance Processing, no edit or void afterwards, "Pending: email ... COA" shown
- [ ] Transmittal PDF: SUPPLIER / ORS/BURS / P.O NO. / AMOUNT / REMARKS, "Received By", form number; 60+ rows go to page 2 with headings
- [ ] DV Processor dashboard shows "Pending DVs"; a user without the DV & Finance section does not
- [ ] PO page banner: "Send the DV to Finance processing" for a printed draft

### CONTEXT.md: addition to decision 64 (and decision 40)
Step 7.2b: the DV and the IAR Transmittal are printed with the same dompdf pipeline as the property forms (A4, generated on every call,
nothing stored). Printing a Draft DV stamps `printed_at` and adds it to the transmittal of the day; any edit clears `printed_at`. "Send
to Finance processing" needs a printed, unedited Draft DV whose review still passes; it sets `sent_to_finance_at`, `sent_by` and
`coa_email_pending_at` (the pending notice; Phase 11 sends the email) and dispatches DvSentToFinanceProcessing. A DV that was sent and comes
back (step 7.3) joins the next transmittal with the remark RETURN. Permission: dv.prepare only.

### PHASE-7-PLAN.md: status
7.2b: BUILT 2026-12-06, tests pending. Next: 7.3 (Finance receipt, returns, disbursement).

### PHASE-9-PLAN.md: edits
- Widget table: "Pending DVs" status BUILT, filled by 7.2b (remove it from the placeholder rows).
- 9.1c: NextStepRule now has `send_dv` (added by 7.2b). Passes 2 and 3 are still open.
