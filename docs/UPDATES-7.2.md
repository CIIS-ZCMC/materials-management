# Updates for PROGRESS.md and CONTEXT.md after Step 7.2 (find and replace)

Apply after the 7.2 tests and the browser check. Every FIND text exists exactly once in the files you attached on 2026-12-03.

## PROGRESS.md

### P1. First line (header): FIND
`Last updated: 2026-12-02 (step 7.1 DONE with 7.1b:`
REPLACE WITH
`Last updated: 2026-12-03 (step 7.2 BUILT, tests and browser check pending; step 7.1 DONE with 7.1b:`

### P2. Same line: FIND
`next: 7.2 Generate the DV)`
REPLACE WITH
`next: run the 7.2 tests and the browser check, then 7.2b Print the DV and the IAR Transmittal)`

### P3. New summary paragraph: FIND (the start of the first "Step 7.1" paragraph)
`Step 7.1 (payment review: supplier checklist, readiness checks, MMS Head override) DONE 2026-12-02`
REPLACE WITH
`Step 7.2 (Generate the DV) BUILT 2026-12-03 (written without Laravel; PHP syntax linted only; tests and browser check pending). SIX migrations (`dv_series`, `dv_numbers`, `disbursement_vouchers`, `dv_deliveries`, `dv_deductions`, `dv_transmittals` + `dv_transmittal_items`), ONE new permission `dv.manage-numbers` (Admin only; 42 permissions), ONE new section `dv-numbers` (Admin screen "DV Numbers"), no library. A DV is generated from a READY payment review (ready or ready with override), pays ONE PO and the deliveries of the review, number `V-26-0001` (suggest, confirm or edit; voided numbers never reused; Admin sets the counter), tax and retention rows SUGGESTED from config `dv.tax` and editable, the accountant under "C. Certified" by the amount due (`dv.accountant_rules`), the Medical Center Chief under "D" from `print.signatories`. Edit only while Draft; void a Draft or Returned DV with a reason. `DvStatus` gained `Voided`. While an active DV exists its review is frozen and its deliveries cannot be voided or reopened. The transmittal tables and a read-only list exist; joining and printing come in 7.2b. The dashboard "Pending DVs" widget was NOT built (needs the current 9.1 files; do it in 7.2b). See CONTEXT.md decision 64.
Step 7.1 (payment review: supplier checklist, readiness checks, MMS Head override) DONE 2026-12-02`

### P4. Plan checkbox: FIND
`- [ ] 7.2 Generate the DV (record, number, editable amounts, transmittal grouping)`
REPLACE WITH
`- [~] 7.2 Generate the DV: BUILT 2026-12-03, tests and browser check pending (record, number, editable amounts; the transmittal tables and list, joining comes in 7.2b). CONTEXT decision 64.`

### P5. Checks: FIND
`## Step 7.1 checks (tests passed 2026-12-02; browser check reported as working by the user)`
REPLACE WITH
`## Step 7.2 checks (pending)
Log in as the DV Processor (DUMMY-0008), the MMS Head (DUMMY-0006) and Admin.
1. Run `php artisan migrate`, then `php artisan db:seed --class=RolePermissionSeeder` (adds `dv.manage-numbers` to Admin).
2. On a READY payment review (7.1) the page shows a "Disbursement voucher" card with "Generate DV". On a review that is not ready it shows the reason instead.
3. "Generate DV": choose the tax type and the type of supplies; the preview shows the suggested deductions and the amount due. Retention starts ticked for equipment types. The DV number is suggested (V-26-0001 style); type another and it is accepted; type a used or voided one and it is refused.
4. After generating: you land on the DV page. The deliveries, invoice and IAR numbers show; the gross is the total of the typed Amounts; "C. Certified" shows an accountant (the line is 500,000.00 of amount due).
5. Edit the draft: change a deduction (its label turns to "Typed"), add a deduction, set the mode of payment (Others asks for a text), save. "Re-suggest all rows and save" brings the suggestions back. A negative row, rows above the gross, an empty payee and a date in another year are refused.
6. The payment review of that DV shows the DV link and its buttons (void, checklist, override) are gone. The delivery cannot be voided or reopened (403 with the DV number).
7. Void the DV with a reason: its number appears on Admin > DV Numbers under voided numbers; the review is editable again and "Generate DV" works with a NEW number.
8. DV list (DV & Finance > Disbursement vouchers): search by number, PO, payee; filter by status. "IAR transmittals" opens an empty list with a note.
9. The MMS Head can open a DV but sees no edit or void. Messenger and Finance get 403 on a DV.
10. Admin > DV Numbers (type the address /admin/dv-numbers until the sidebar item is added): set the counter, see the voided numbers. A counter at or below the highest recorded number is refused.
11. The PO page shows a chip "DV V-26-0001 (Draft)" next to the review chips.

## Step 7.1 checks (tests passed 2026-12-02; browser check reported as working by the user)`

### P6. Key files: FIND
`- Step 7.1: `app/Support/PaymentReadinessRule.php``
REPLACE WITH
`- Step 7.2: `app/Support/DvRule.php` (generate, edit, void rules and the "active DV" readers used by `DeliveryRule`, `DeliveryDocumentRule` and `PaymentReadinessRule`), `DvAmountRule.php` (tax, retention, amount due), `DvSignatoryRule.php`, `DvNumberFormat.php`, `app/Services/DisbursementVoucherService.php`, `DvNumberService.php`, `app/Policies/DisbursementVoucherPolicy.php`, models `DisbursementVoucher`, `DvNumber`, `DvSeries`, `DvDeduction`, `DvTransmittal`; config `dv.numbering`, `dv.tax`, `dv.accountant_rules`, `dv.modes_of_payment`, `dv.transmittal`; pages `resources/js/pages/dv-finance/vouchers/*` and `admin/dv-numbers/index.tsx`.
- Step 7.1: `app/Support/PaymentReadinessRule.php``

### P7. Decisions log: FIND
`- 2026-12-02: Steps 7.1 and 7.1b (CONTEXT.md decision 62)`
REPLACE WITH
`- 2026-12-03: Step 7.2 (CONTEXT.md decision 64). All six proposals approved as recommended: number V-26-0001; DvStatus gets Voided; a delivery on ANY active DV (also a draft) cannot be reopened or voided; a returned DV may join a later transmittal; retention is a tick that starts on for equipment types; the dashboard widget was left for 7.2b because the 9.1 files were not attached.
- 2026-12-02: Steps 7.1 and 7.1b (CONTEXT.md decision 62)`

### P8. Open questions: FIND
`## Open questions`
REPLACE WITH
`## Open questions
- 2026-12-03 (7.2, ask Accounting; M2, M7, M8 of PHASE-7-PLAN.md): (1) the real DV number format (the workbook prints "V - 25 -" plus a serial; built `V-26-0001`); (2) the tax rates: the workbook takes withholding tax 1% and VAT 5% on gross / 1.12 for a VAT-registered supplier, 1% (services 10%) of the gross for a non-VAT one, and ALSO 5% VAT of the gross from a non-VAT supplier, which looks wrong (kept only because the workbook does it, row `vat` of `non_vat`); retention 5% for equipment types and 1% for the rest; (3) the accountant line: above 500,000.00 of the AMOUNT DUE (as the workbook does) or of the gross, and the two names; (4) the "Type of supplies" list; (5) the pending dashboard widget "Pending DVs" (7.2b).`

## CONTEXT.md

### C1. New decision: FIND (the blank line before the Assumptions heading)
`
## Assumptions to confirm with MMS or IT (do not block work)`
REPLACE WITH
`
64. **Disbursement Voucher (step 7.2, built 2026-12-03 without Laravel, PHP linted only; tests and browser check pending):** Part 4 step 2. **Tables:** `dv_series` (year unique, `next_number`), `dv_numbers` (unique `number`, series, sequence, status used or void, void reason and who; never deleted), `disbursement_vouchers` (the header: review, PO, number, `status`, `dv_date`, fund cluster, mode of payment, payee name / address / TIN, PR no., PO no., ORS/BURS no., responsibility center, MFO/PAP, particulars, remarks, `tax_type`, `supply_type`, `gross_cents`, `tax_snapshot`, accountant and approver name and position, `rule_provisional`, void columns; amount due and the invoice and IAR lists are DERIVED, never stored; `active_review_id` unique nullable = the review id while the DV is not voided), `dv_deliveries` (DV, delivery, `active_delivery_id` unique nullable: a delivery is on at most one ACTIVE DV), `dv_deductions` (kind, label, `amount_cents`, source suggested or typed, `rate_bp`, sort), `dv_transmittals` + `dv_transmittal_items` (a dated list of DVs, no number; unique on (transmittal, DV) so a returned DV may join a later one). **Who:** existing `dv.prepare` generates, edits and voids; reading a DV needs `dv.prepare` or `dv.override-incomplete`; Messenger and Finance screens come in 7.3. ONE new permission `dv.manage-numbers` (Admin; 42 in all) and section `dv-numbers`. **Generate:** only from an open review whose state is ready or ready with override (`PaymentReadinessRule::evaluate()`), with no active DV; the gross is the sum of the typed Amounts of the review's deliveries (nothing to pay at zero); payee, PR and PO number are snapshots. Lock order PO, review, DV, deliveries (lowest id first); the number is reserved inside the DV save. **Number:** `V-26-0001` (`dv.numbering` prefix, year digits, padding; a GUESS), IAR pattern (suggest does not use it up; confirm or type; unique index; voided numbers never reused; Admin sets the counter above the highest recorded). **Amounts (`DvAmountRule`, config `dv.tax`, PROVISIONAL):** all in centavos, each row rounded half up. VAT-registered: base = gross / 1.12, withholding tax 1% and VAT 5% of the base; Non-VAT: withholding tax 1% (services 10%) and 5% VAT of the gross (kept as in the workbook, to confirm); Tax-exempt: no tax rows. Retention (5% equipment types, 1% others) of the GROSS, only when ticked (starts on for equipment types). The system only SUGGESTS the rows; staff change, add or remove them; a row equal to a suggestion keeps the label "suggested". Amount due = gross minus the rows (never negative). Check: the sample voucher 720,000.00 gives 6,428.57, 32,142.86, 36,000.00 and due 645,428.57. **Signatories (`DvSignatoryRule`):** "C. Certified" by the amount due above or at/below 500,000.00 (`dv.accountant_rules`, two names); "D. Approved for payment" = the newest entry of `print.signatories`; both copied onto the DV when it is saved. **Edit:** only while Draft (a Returned DV goes back to Draft through the existing move in 7.3), the date must stay in the year of the number, every change audited (`dv_updated` with old and new). **Void:** a Draft or Returned DV with a reason of 5 to 500 characters through `StatusTransition` (`DvStatus::Voided` added: Draft and Returned may move to it; it is final); the number is voided with it, the review and the deliveries are free again, a new DV may be generated with a NEW number. **Effects on 7.1 and 5.x:** while an active DV exists its payment review is frozen (checklist, override and void refused, `PaymentReadinessRule::frozenBlockReason`); a delivery on ANY active DV (also a draft) cannot be voided (`DeliveryRule`) or reopened (`DeliveryDocumentRule`). Audit log `dv`: `dv_generated`, `dv_updated`, `dv_voided`, `dv_number_reserved`, `dv_number_voided`, `dv_counter_set`, `status_changed`. **Not built (7.2b / 7.3):** printing the DV and the IAR Transmittal, joining the day's transmittal, sending to Finance, the Messenger and Finance screens, the dashboard widget "Pending DVs". The sidebar item "DV Numbers" and the links are by hand (see the step notes).

## Assumptions to confirm with MMS or IT (do not block work)`
