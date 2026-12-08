# PHASE-7-PLAN: Part 4, DV preparation and finance processing

**UPDATED 2026-12-08 after 7.3b. UPDATED 2026-12-07 after 7.3a (see the status table, carry-over notes 3 and 6, and section 7.3 with the 7.3b prompt).** **Written 2026-12-01 (step 7.0, planning only: nothing built, no project file changed). UPDATED 2026-12-02 after step 7.1 (and 7.1b) was built and checked: see "Update after 7.1" in section 1, the status line of 7.1, the changed attach lists and prompt of 7.2, and the new questions M14 and M15 in section 6.**
Replaces Phase 7 of DEVELOPMENT-GUIDE.docx (written 2026-11-12, before Phases 4 to 6 existed).
Sources: the final flowchart `MMS_PO_to_DV_Workflow.pdf` (Part 4, Flow C and the system-wide requirements; it wins over the briefing), the briefing (slide 10), CONTEXT.md (decisions 1 to 61), PROGRESS.md (to 2026-11-29), PHASE-6-PLAN.md, the office workbook `VOUCHER_JANUARY_2026.xlsm` (sheets Main, Voucher, Certification, PRICE DIFFERENTIAL, Transmital, TRANSMITAL TO PROCUREMENT, vat computation) and the scanned IAR (form ZCMC-F-MM-03 Rev. 4).
Where this file differs from the guide, this file wins. Same use as before: one step per chat, attach CONTEXT.md and PROGRESS.md (updated after the previous step) plus the files listed.

**What I could NOT check (7.0 had no project code):** the permission names in `config/mms_access.php`, the section list (including `dv-finance`), the `DvStatus` enum file and the routes. CONTEXT.md decision 17 gives the DV statuses; the DV-related permission names are not written in CONTEXT.md or PROGRESS.md. Section 5 therefore lists what is NEEDED in plain words and says "look for an existing permission first". Step 7.1 starts by printing `php artisan mms:access-matrix` and reading the three files, and it must NOT invent a permission that already exists under another name.

---

## 1. Where we are

| Step | Status | Result |
|---|---|---|
| Phases 0 to 6 | Done | Through 6.3 (decisions 1 to 61). 41 permissions (7.1 added none). Full `php artisan test` 2026-12-02: 3 failed (the known kit tests), 3 skipped, 584 passed (5,024 assertions). |
| 9.1 | Built early in another chat | Dashboard widgets (CONTEXT decision 63). `DashboardTest` 13 passed. Placeholder cards for 7.2, 7.3, 8.1 and 8.2: each of those steps replaces its placeholder (see `config/dashboard.php`). |
| 7.0 | **Done 2026-12-01** | This plan. |
| 7.1 | **Done 2026-12-02** (7.1 and 7.1b) | Payment review (supplier checklist by mode of procurement, readiness checks) and the MMS Head override. `PaymentReviewTest` 42 passed (663 assertions); full run 584 passed, 3 known kit failures, 3 skipped. CONTEXT decision 62. |
| 7.2 | **Done** (tests passed, reported by the user 2026-12-06) | Generate the DV (record, number, editable amounts, transmittal tables and list). |
| 7.2b | **Done 2026-12-06** | Print the DV and the IAR Transmittal, send to Finance processing. `DvPrintTest` 21 passed (244 assertions); browser check by the user: working. One migration (4 columns), no new permission. Also filled the dashboard widget "Pending DVs" and added the step `send_dv` to `NextStepRule`. |
| 7.3a | **Done 2026-12-07** (tests and browser check reported by the user) | Handover, Finance confirms receipt, Cashier disburses or Finance returns, DV Processor reopens, `PoClosingRule::sync()` / `syncClosed()`. One migration (`dv_handovers` + 13 columns), no new permission. Fix the same day: the "DV and Finance" menu item opens the DV list for Messenger and Finance. CONTEXT decision 64, `STEP-7.3a-NOTES.md`. |
| 7.3b | **Done 2026-12-08** (tests and browser check passed) | Display part of 7.3 (built as planned; "PO and DV summary" built as `payment_pipeline`; no migration, no permission): PO "Payments" tab, dashboard widgets "DV processing status" and "Pending Finance returns" ("PO and DV summary" to decide), the 7.3 steps in `NextStepRule`, the PO progress bar steps IAR transmittal and Finance. |

Numbers to remember: decisions run to 63 (62 = payment review, 63 = dashboard; **new ones start at 64**); test helper prefixes already used: `delivery*`, `ddoc_`, `po_doc_*`, `po_types_*`, `ditem_`, `ditem2_`, `damt_`, `dfull_`, `prop_`, `pprint_`; new ones proposed here: `dvrev_` (7.1, used), `dv_` (7.2), `dvprint_` (7.2b), `dvfin_` (7.3).

**Before 7.1 (DONE 2026-12-02; kept for the record):**
1. Run the full `php artisan test` once and write the numbers in PROGRESS.md (not run since 2026-11-26).
2. Rerun `php artisan test --filter=PropertyPrintTest` (the Fund Cluster fix of 6.3 was copied after the last run) and open one ICS PDF in the browser (never seen).
3. Attach the latest `config/mms_access.php`, the `DvStatus` enum, `routes/web.php` and the output of `php artisan mms:access-matrix` to the 7.1 chat (see section 5).
4. The SANITIZED workbook already exists: `SAMPLE_DV_and_Transmittal_Forms.xlsx` plus its PDF preview (made in 7.0 from the office workbook: fake suppliers, people and amounts; the fixed officials (Accounting heads, Medical Center Chief, the two regular signatories) kept as printed on the form so the session sees the real values for config; the macro amount-in-words replaced by sample text). Attach ONLY these in 7.2 and 7.2b. The real workbook stays out of chats (PHASE-6-PLAN note 10); it holds real supplier and staff names.

### Update after 7.1 (2026-12-02): what 7.2 must know

- **Permissions found (nothing was added):** `dv.review-checklist` (DV Processor job: start a review, mark the checklist, void a review), `dv.override-incomplete` (MMS Head role: override; the Head may also read a review). `dv.prepare` and `dv.forward` (DV Processor and Messenger) and the `finance.*` names already exist in `config/mms_access.php` and belong to 7.2 and 7.3: map them first. Still to propose in 7.2: the DV counter permission (`dv.manage-numbers`, Admin) and its section.
- **Section `dv-finance`** opens with any of the 7 DV and finance permissions. Messenger and Finance can open the landing page (`/dv-finance`, it shows them a note) but get 403 on a review. Admin, Procurement and Inventory Team are outside the section (403). Admin, MMS Head, Finance and Procurement are outside `section.deliveries`, so review pages link to the PO page, not the delivery pages.
- **Tables built:** `payment_reviews` (PO, `status` open or voided, `rule_provisional`, `checklist_snapshot` json, override columns, void columns), `payment_review_deliveries` (unique nullable `active_delivery_id` = the database backstop: a delivery on at most one OPEN review; NULL once the review is voided), `payment_review_checklist` (item key, label, state ok / missing / na, note, `set_by`). Enum `PaymentReviewStatus` (open, voided; reason required for voided; void goes through `StatusTransition`, audit log `dv`).
- **Rule class `App\Support\PaymentReadinessRule`** reads `dv.checks` (severities block / waivable / warn). `evaluate($review)` returns `state` (`ready`, `needs_override`, `ready_with_override`, `blocked`), `checks`, `block_failed`, `waivable_failed`, `warnings`, `covered`. **7.2 and 7.2b must call this same rule** to decide whether a DV may be generated, printed and sent (generate: `ready` or `ready_with_override`). The override snapshot stores per-check failing ids and covers a check only if EVERY current failing id is inside the snapshot (decision 62).
- **Eligible deliveries (62a):** only "Documents complete", not voided, with an active quantity row, and not on another open review. The delivery set of a review is fixed: to change it, void the review and start a new one. A DV in 7.2 starts from a READY review.
- **Supplier checklist (7.1b):** one list per MODE OF PROCUREMENT (the PO's `mode_of_procurement` text): Competitive (form ZCMC-F-ACCTG-06-G Rev. 3), Small Value (06-C Rev. 3), Emergency (06-D Rev. 4), all effective July 21, 2026, read from the scanned office forms (config `dv.supplier_checklist.forms` and `mode_map`). A PO with no or an unknown mode gets the fallback form (Competitive) and the page says so. A review COPIES its list when it starts (`checklist_snapshot`), so editing the config never changes an open review. Required items must be OK or N/A; "if applicable" items never block. The DV, IAR, charge invoice / DR and ICS are NOT checklist items (the system holds or makes them). OSS = Omnibus Sworn Statement, ITR = Annual Income Tax Return. Still pending MMS confirmation (M4, M14).
- **Deviations kept:** no repository interface in 7.1 (the Service and the rule query the database directly, as `DeliveryTotals` does); a voided review writes the `status_changed` audit event, not a separate `dv_review_voided`; the frontend uses literal URLs (`/dv-finance`, `/payment-reviews/...`) instead of wayfinder imports. The queue has no search box.
- **Files built in 7.1 (attach them to 7.2):** `PaymentReviewStatus.php`, `PaymentReview.php`, `PaymentReviewChecklistItem.php`, `PaymentReadinessRule.php`, `PaymentReviewPolicy.php`, `PaymentReviewService.php`, `PaymentReviewController.php`, the four Form Requests (`StorePaymentReviewRequest`, `SavePaymentReviewChecklistRequest`, `RecordPaymentOverrideRequest`, `VoidPaymentReviewRequest`), the four migrations (`2026_12_01_110000` to `110200` and `2026_12_02_090000`), `po-payment-actions.tsx`, `payment-shared.tsx`, `pages/dv-finance/index.tsx`, `pages/payment-reviews/create.tsx` and `show.tsx`, `PaymentReviewTest.php`. Changed: `routes/web.php`, `config/mms.php` (`dv.*`), `PurchaseOrderController` (the `payment` prop of the PO detail), PO `show.tsx`.
- **Test run note (Windows):** `php artisan test` runs the tests in a child PHP process, so `php -d memory_limit=...` is ignored by it. The full run crashed in dompdf (`addImagePngAlpha`, 128 MB) until the memory limit was raised for the test process (`php -d memory_limit=-1 vendor/bin/pest` or an `<ini name="memory_limit" .../>` line in `phpunit.xml`). Root cause to fix later (not in Phase 7): the 1.2 MB `public/images/DOH.png` used in PDFs; use a small copy (decision 27).

**Before 7.2 (10 minutes):**
1. Update PROGRESS.md and CONTEXT.md with `UPDATES-7.1-9.1.md` (decisions 62 and 63, the 7.0 entries, the 7.1 and 9.1 lines).
2. Ask MMS the new questions M14 and M15 (section 6) together with M1 to M13; none blocks 7.2.
3. Attach the files listed in 7.2 below (the 7.1 files are the new ones).

---

## 2. What the sources say about Part 4

### 2.1 The flow (flowchart wins over the briefing)

Briefing slide 10 and flowchart Part 4 agree on the sequence: (1) DV Processor reviews the supplier document checklist; (2) the system auto-generates the DV (editable) and the IAR Transmittal; (3) "Documents incomplete?": if yes the MMS Head may overwrite the block and let processing continue; (4) print DV and Transmittal; (5) status becomes "For Finance Processing" and the PO files plus transmittal are emailed to COA (email later: event only); (6) the Messenger forwards the DV and supporting documents to Finance, **with signature and photo documentation (subject to DPU clearance)** (new in the flowchart); (7) Finance confirms receipt (an eSignature in the briefing; built as a manual confirm); (8) Cashier marks "payment disbursed", or Finance returns the transaction with remarks. Step 8 is NOT restated in the final flowchart (carried over from the briefing, still flagged red, "TBD for Finance's approval"). The lane called "MMS: Person B" is read as the DV Processor job. The briefing calls the same team "DV Team", and the Head "Sir Jay".

Flow C adds one rule for Part 4: the DV is forwarded to Accounting only when delivery and supporting documents are complete.

### 2.2 What the office workbook shows (the process MMS runs today in Excel)

| Finding | What it means for the plan |
|---|---|
| Sheet **Main** is one row per DV (about 500 rows in this one workbook; the running number in column A is the DV serial). Columns: supplier, PO no., PR no., ORS/BURS, PO total, tax (VAT-REG / NON-VAT), type of supplies, description, end-user, signatory, **invoice (several invoice numbers in one cell)**, **invoice total (a sum of several invoices)**, delivery term (text such as "FIRST DELIVERY", "SECOND AND THIRD DELIVERY"), remarks ("PENALTY" on about 3 rows in 10, "CANCELLATION"). | One DV pays **one PO** and covers **one or more deliveries** (each delivery = one invoice = one IAR in our model). This supports decision 2 and drives default D1. Penalty (liquidated damages) is common, so it cannot be ignored: see D8 and question M9. |
| Sheet **Voucher** (form "Adopted from Government Accounting Manual: Appendix 32"; A4 portrait; **eight variants on one sheet**: w/o RETENTION, w/ RETENTION, RETENTION (the retention amount itself), For TRANSFER (moving retention cash from MDS to trust), tax-exempt w/o and w/ retention, VAT and non-VAT w/o and w/ retention). Fields: Fund Cluster, Date, DV No. (printed "V - 25 -" plus the serial), Mode of Payment (MDS Check, Commercial Check, ADA, Others), Payee, Address, TIN/Employee No., ORS/BURS No., Particulars with a to f (PR #, P.O No., Invoice No., ORS/BURS No., Inspection and Acceptance Report, Certificate of Availability of Funds), Responsibility Center, MFO/PAP, Amount; deductions "LESS 1% W/Holding Tax" and "5% VAT"; Amount Due; **A** Certified (requisitioner / end-user); **B** Accounting Entry (account title, UACS code, debit, credit); **C** Certified (cash available; subject to ADA; supporting documents complete and amount claimed proper) by the Head of the Accounting Unit; **D** Approved for Payment (the Medical Center Chief); **E** Receipt of Payee (Check/ADA No., date, bank name and account number, signature, Official Receipt no. and date); JEV No. | The DV layout is a real form to reproduce in 7.2b (reuse the 6.3 print code). Several fields are printed blank or typed by Accounting. |
| The workbook computes tax: VAT-registered suppliers: withholding 1% and VAT 5%, both on amount / 1.12; non-VAT: 1% (services types 10%) and 5% of the gross. Retention (variant "w/ RETENTION"): 5% for equipment types (medical, office, other equipment, motor vehicle, medical books), 1% for the rest. The accountant who signs depends on the amount (above 500,000 one person, otherwise another). | Rates, type lists and the 500,000 line are **provisional config values to be confirmed by Accounting** (they are tax rules and change). The DV stays editable (flowchart), so the system only SUGGESTS the figures. |
| Sheet **Transmital** (print area: a short list): a **date** at the top and rows of Supplier, ORS/BURS, P.O No., Amount, Remarks, Supplies type; the word "RETURN" appears in the remarks when Finance returned a DV. The form's own footer reads ZCMC-F-MM-35 Rev. 1, effectivity April 1, 2022. | The "IAR Transmittal" looks like a **dated batch list of DVs**, not one sheet per DV. No transmittal number is visible. See D3. |
| Sheet **TRANSMITAL TO PROCUREMENT** (2022): a list of POs sent back to Procurement with remarks naming MISSING documents (abbreviations such as OSS, ITR, PHILGEPS, MAYOR'S PERMIT, SCANNED PO, COA TRANSMITTAL, BAC RESO, INVITATION TO BID). | This is the real "supplier document checklist" in daily use: the abbreviations give a SAMPLE list for the 7.1 checklist (my reading of the abbreviations is a guess: confirm). A "return to Procurement" action is NOT in the flowchart: recorded as question M4, not built. |
| Sheets **Certification** (retention fee certification: liquidated damages, items free of defects, consumed, conditions complied; signed by end-user and the Supervising Administrative Officer, approved by the Medical Center Chief) and **PRICE DIFFERENTIAL** (payment computation: undelivered or cancelled items replaced by purchase from other sources). | Not in the flowchart. Not built in Phase 7; parked (question M9). The DV must however let staff type deductions so these cases can be paid. |

### 2.3 What the IAR scan shows (form ZCMC-F-MM-03 Rev. 4, effectivity 2024-10-01)

Fields: Entity Name, Fund Cluster, Supplier, P.O No./Date, Requisitioning Office/Dept., Responsibility Center Code, IAR No. and date, Invoice No. and date, items (stock no., item code, description with brand, manufacturer, country, lot and expiry, unit, quantity), remarks; Inspection (date inspected, inspection officer, end-user) and Acceptance (date received, "Complete / Partial" tick, MMS Head/Supervisor signature). The IAR is **scanned and uploaded** (5.3), not generated: nothing in Part 4 asks the system to print an IAR. Two points matter here: (a) the IAR's Complete/Partial tick is a paper fact the system does not hold (question M12); (b) the "Responsibility Center Code" on the IAR is the source of the DV's "Responsibility Center" (the system holds neither: it is typed or left blank).

### 2.4 What the system already holds for a DV

PO number, PR no. (`purchase_orders.pr_no`), supplier name, address and TIN (`suppliers`), per delivery: invoice no., IAR number, Fund Cluster, typed Amount in centavos, date received, end-user name and position (typed by hand), and the derived value of the quantities and the amount checks (6.1d). **Not held:** ORS/BURS No., Responsibility Center, MFO/PAP, mode of payment, tax type (VAT-reg / non-VAT), accounting entries, Check/ADA no., JEV no. They are typed on the DV (D8).

---

## 3. Carry-over notes (do not lose them)

1. **Section gate lesson (6.2).** A section opens with any ONE of its permissions. The Inventory Team needed its own section because it held no `delivery.*` permission. For Part 4, check that EVERY job that must open a DV page (DV Processor, Messenger, Finance, MMS Head, and the Admin if wanted) holds at least one permission that is in the `dv-finance` section (or its own section). Admin, MMS Head, Finance and Procurement are still outside `section.deliveries`.
2. **Lock order:** PO row first, then delivery row; a DV lock goes AFTER the PO row and BEFORE the delivery rows it holds (to be fixed in the 7.2 prompt: PO, review, DV, deliveries).
3. **Rules are classes** (`PoDocumentRule`, `DeliveryRule`, `DeliveryDocumentRule`, `DeliveryItemRule`, `PropertyDocumentRule`, `PropertyPrintRule`): they return a block reason or null; Policy and Service both call them (the Service again under locks). New: `PaymentReadinessRule` (7.1), `DvRule` (7.2, and the 7.3a receive/disburse block reasons), `DvPrintRule` (7.2b), `PoClosingRule` (7.3a). There is no `DvFinanceRule`.
4. **Status changes** only through `StatusTransition::apply()`; audit through `Audit::log()`, labels in `config/mms.php`. DV statuses (decision 17): draft, for_finance_processing, received_by_finance, payment_disbursed, returned (reason required); returned goes back to draft.
5. **Derived values are computed, never stored** (decision 1.4): readiness, amounts due, "ready for DV", paid or unpaid deliveries, PO closed.
6. **`syncClosed()`** BUILT in 7.3a as `PoClosingRule::sync()` (also `PurchaseOrderService::syncClosed()`), the only writer of `closed_at`; the TODO in `DeliveryService::void()` is gone. 8.1 only has to call it after a cancel or terminate.
7. **Print code to reuse (6.3 and 4.6):** `Renderer`, `Html::lines()` with a fixed line height, `Ab`, `Fonts`, `Paper`, `PropertyFormParts` as the pattern for shared parts, `PropertyPrintService / Controller / Rule`, `PropertyPolicy::print`, audit event `property_printed`. No new library. The workbook sheets are set to A4 portrait.
8. **Emails stay out (decision 9):** "email to COA" is an event plus a pending notice only.
9. **Open and unchanged from earlier phases:** supporting-documents list for the Part 2 gate (default DR, OR, IAR), Advance Notice Letter placement, grace period, offline scope, Flow A approval, the 50,000 / 1,000 lines (6.2).
10. **Roles are dummy** (DUMMY-0008 DV Processor, DUMMY-0009 Messenger, DUMMY-0006 MMS Head, DUMMY-0007 Finance). Before go-live ask who really does each step (PHASE-6-PLAN note 12). A user may hold several jobs.
11. **Environment:** Windows, PowerShell, Pest with SQLite; code is written without running it; the first test run may show small errors in the tests themselves.

---

## 4. PROVISIONAL defaults (build now, confirm with MMS later)

These are NOT final. They are built so that MMS's answer is a configuration change, not a rewrite. Every record that depends on one stores a snapshot and a `rule_provisional` marker.

| # | Question | Provisional default | How it stays easy to change |
|---|---|---|---|
| **D1** | DV per PO or per delivery? | **One DV pays ONE PO and covers ONE OR MORE of its deliveries** (the workbook has "SECOND AND THIRD DELIVERY" on one DV and a sum of invoices as the amount). A delivery can be on at most one ACTIVE (not voided) DV. Several POs on one DV are not allowed. A delivery is offered for a DV only when it is "Documents complete", not voided and has at least one active quantity row. | Config `dv.scope` = `po_deliveries` (default). One rule class decides what a DV may contain. A pivot table (`payment_review_deliveries`) holds the link, so "one DV per delivery" is the same table with a limit of 1 (`dv.max_deliveries`, null = no limit). |
| **D2** | DV numbering | Reuse the IAR / property pattern (5.1, 6.2): one series per year, the system suggests the next number, staff confirm or edit, the database rejects duplicates, voided numbers stay recorded and are never reused, the Admin sets the starting counter. Format **`V-26-0001`** (the sheet prints "V - 25 -" plus a serial; the real format is a guess). The number is reserved when the DV is generated. | Config `dv.numbering` (prefix, year digits, padding). One Admin screen "DV Numbers" (new permission like `property.manage-numbers`). |
| **D3** | IAR Transmittal shape and number | The Transmittal is a **dated list of DVs** (supplier, ORS/BURS, PO no., amount, remarks, supplies type: the columns of the sheet). When a DV is printed it joins the **open transmittal of that day** (created on the first print); the Processor can print the whole list again. A DV is on at most one transmittal. **No number series** (none is visible): it is identified by its date and system id. A DV returned by Finance keeps its row marked "RETURN" in remarks. | Config `dv.transmittal.mode` = `daily_batch` (alternative `per_dv`: one transmittal per DV, as the flowchart box suggests). `dv.transmittal.numbered` = false. The 7.2 session shows the table design and waits for my OK. |
| **D4** | What is "documents incomplete"? | A list of CHECKS read from config (`dv.checks`), each with a severity: `block` (nobody can waive it), `waivable` (the MMS Head may override), `warn` (information only). Defaults: `delivery_documents` (every delivery of the DV is "Documents complete"): **waivable**; `supplier_checklist` (every required supplier-document item is marked ok or n/a by the reviewer): **waivable**; `has_quantities` (every delivery has an active quantity row): **block**; `po_state` (PO verified, not cancelled or terminated, not closed): **block**; `no_voided` (no voided delivery on the DV): **block**; `property_docs` (see D5): **waivable**; `amount_check` (typed Amounts vs the value of the quantities, 6.1d): **warn**. | `dv.checks` is one list in `config/mms.php`; changing a severity is one line. One rule class, `PaymentReadinessRule`, is the only place that applies them. |
| **D5** | Do pending property documents (PAR / Sub-PAR / ICS) block payment? | **Yes, but waivable.** Equipment lines of the DV's deliveries that still wait for the Inventory Team decision or document (the 6.2 derived state "pending") make `property_docs` fail; the MMS Head may override with a reason. Lines that are "not equipment", "neither applies, remarks given" or "documents issued" pass. The flow puts Step 6 before Part 4, which is why it is a gate and not only a dashboard item. | `dv.checks.property_docs` = `waivable` (alternatives `block`, `warn`). |
| **D6** | Override scope | Only the **MMS Head** (a new permission, unless one already exists). The override is **per payment review**, needs a reason of 5 to 500 characters, and stores a SNAPSHOT of the failed `waivable` checks it waived. It never waives a `block` check. It covers only those checks: if the review later fails a check that was not in the snapshot (a file was voided, a delivery reopened), the DV is blocked again. Audited. Not a "bypass everything" switch. | `dv.override.permission` is the permission name (config), severities as in D4. |
| **D7** | PO whose delivery is not complete | **A partly delivered PO can still be paid for the deliveries that ARE complete** (the workbook pays "FIRST DELIVERY", "SECOND DELIVERY" and so on). A delivery still "For uploading" is listed with the reason and cannot be put on a DV (unless the MMS Head overrides `delivery_documents`, D4). The DV shows an information line "Ordered X, delivered Y so far". A fully delivered PO is not required. | Same checks as D4. |
| **D8** | DV content and amounts | The DV is **prefilled and editable while it is a draft**: Payee (supplier name, address, TIN, snapshot), Fund Cluster (from the deliveries; if they differ, the Processor types it), PR no., PO no., invoice numbers, IAR numbers (listed), **gross amount = the sum of the typed Amounts of the DV's deliveries** (editable; a difference from the sum is shown as a warning, never blocked), ORS/BURS No. (typed), Mode of Payment (typed), Responsibility Center and MFO/PAP (typed, blank by default), **tax type** (VAT-reg / non-VAT) and **supply type** chosen by the Processor. **Deductions are rows (label, amount)**: the system SUGGESTS withholding tax, VAT and retention from config (`dv.tax`: the rates and type lists read from the workbook, marked provisional); staff accept or edit each row. Amount due = gross minus deductions (derived). The Head of the Accounting Unit printed on the form follows `dv.accountant_rules` (line 500,000; two names and positions in config, newest effective date wins). "Approved for payment" signatory: config. Penalty (liquidated damages), price differential and retention certificates are NOT computed: staff type them as deduction rows. | All rates, lines and names in `config/mms.php` under `dv.*`, flagged `dv.provisional` = true. Each DV snapshots its tax type, supply type, rates used and `rule_provisional`. |
| **D9** | Printing | DV and Transmittal are **generated and downloaded only, never stored** (decision 40 pattern), A4 portrait (the workbook is A4), ONE layout with the retention row shown only when the DV has a retention deduction (the workbook has eight variants: the plain DV and the retention DV are built; the "For TRANSFER" and "RETENTION" vouchers are parked, question M9; the tax-exempt and VAT / non-VAT variants differ only in the deduction rows, which are typed). Printing never changes the status by itself: an explicit "Send to Finance processing" button does, and only after at least one print. Audit `dv_printed`, `transmittal_printed`. | `dv.print.*` (paper, signatory names, footer text exactly as printed, "Goverment" spelling kept). |
| **D10** | Handover (signature and photo, subject to DPU clearance) | The Messenger records the handover: date and time (typed or now), the name of the person at Finance who received it (typed), remarks, and **optionally** an uploaded **scan of the signed copy** (pdf, jpg, png, stored on the private disk like other files). The **photo** upload exists but is OFF until DPU clears it. No new DV status (the enum has none between "for finance processing" and "received"). | Config `dv.handover.signature_scan` (default true, optional) and `dv.handover.photo_enabled` (default false). |
| **D11** | Finance steps | One Finance role covers Finance/Accounting and the Cashier (CONTEXT.md). Finance **confirms receipt** (manual button, `for_finance_processing` to `received_by_finance`). Then the Cashier **marks payment disbursed** and the system records the Check/ADA number, date, bank and account (typed), OR no. and date (optional) and the JEV no. (optional), or Finance **returns** the DV with remarks (reason 5 to 500 characters; `returned`; the DV Processor corrects it as a draft and sends it again, the transmittal row keeps the word RETURN). | `dv.finance.*` config for which payment fields are required. The list of payment fields is a guess from section E of the form. |
| **D12** | A wrong DV | Never edited after it is sent. A draft DV can be **voided with a reason** and generated again; its number is never reused. This needs a new DV status `voided` (draft and returned to voided), which changes the enum and `StatusModelTest`: the 7.2 session must ask before adding it. | The only alternative is a `voided_at` flag; the project pattern is a status. |
| **D13** | PO closing | `syncClosed()` (decision 20) sets `closed_at` when [the PO is fully delivered, OR cancelled or terminated] AND every non-voided delivery that has quantities is on a DV in `payment_disbursed`. A cancelled or terminated PO with nothing delivered closes at once (assumed in decision 20). It runs in the same transaction as the change that can alter the answer (DV disbursed, delivery voided or reopened, PO cancelled). A DV that is returned or voided reopens the question by itself (derived), and `closed_at` is cleared if the rule stops holding. | The rule is one method. Confirm with MMS that one DV per delivery set is how payment is tracked (M1). |

**Safeguards for every provisional default** (same as PHASE-6-PLAN): (1) each DV and review stores a snapshot and `rule_provisional`; (2) a wrong record is voided and reissued, never edited; (3) a visible notice on the DV screens "Checks, numbering, tax figures and forms are provisional, pending MMS and Accounting confirmation" that disappears when `dv.provisional` is false; (4) boundary tests (the 500,000 accountant line: 500,000.00 and 500,000.01; a check at each severity; the override waiving only its snapshot); (5) every default stays in PROGRESS.md "Open questions" as "built on provisional defaults, confirm with MMS".

---

## 5. Statuses, permissions and sections

### 5.1 Statuses
- **Exists (decision 17, enum `DvStatus`, not read in 7.0):** draft, for_finance_processing, received_by_finance, payment_disbursed, returned. Moves: draft to for_finance_processing to received_by_finance to payment_disbursed or returned; returned to draft. Reason required: returned.
- **Proposed new:** `voided` (D12), only after OK. Nothing else: handover, override and printing are records, not statuses. Review, readiness and "ready for DV" are derived.
- Delivery and PO statuses do not change in Part 4. The PO badge stays as in 6.1.

### 5.2 Permissions (what is NEEDED; look for an existing name first)
Today: 41 permissions (7.1 added none). Mapped in 7.1: review, start, checklist and void = `dv.review-checklist`; override = `dv.override-incomplete`; DV generation / editing / printing and sending to Finance processing are probably `dv.prepare` (and `dv.forward` for the Messenger handover): 7.2 confirms from `config/mms_access.php` before proposing anything; Finance steps = the `finance.*` names. Only the DV counter permission is still to propose.

| Need | Default holder | Name to look for first | If none exists (proposed, rename to fit) |
|---|---|---|---|
| Open the DV pages (list, detail, queue) | DV Processor, Messenger, Finance, MMS Head (Admin optional) | `dv.view` | `dv.view` |
| Review the supplier checklist, build a payment review, generate, edit, void and print a DV and the transmittal, send to Finance processing | DV Processor job | `dv.*` (generate / review / print) | `dv.review`, `dv.generate`, `dv.print` |
| **Override** the waivable checks | MMS Head only | `dv.override` or similar | `dv.override-incomplete` |
| Record the handover | Messenger job | `dv.forward` or similar | `dv.handover` |
| Confirm receipt, mark disbursed, return with remarks | Finance role | `finance.*` | `finance.confirm-receipt`, `finance.disburse`, `finance.return` |
| Set the DV counter (Admin screen "DV Numbers") | Admin only | none | `dv.manage-numbers` (like `property.manage-numbers`, `iar.manage`) |

Tell me before adding any permission. After adding or renaming one: `php artisan db:seed --class=RolePermissionSeeder`, then `config:clear`.

### 5.3 Sections
`dv-finance` exists (named by the user; its permission list was not readable in 7.0). The 7.1 session must check that the DV Processor, Messenger, Finance and MMS Head presets each hold a permission that opens it, and whether the Admin counter screen needs its own section `dv-numbers` (yes by the property and IAR pattern). Remember Admin, MMS Head, Finance and Procurement cannot open delivery pages (`section.deliveries`): the DV pages must link to a delivery only through pages these roles can open (the PO page).

### 5.4 Config keys (all new, in `config/mms.php`, `dv.provisional` = true)
`dv.scope`, `dv.max_deliveries`, `dv.numbering`, `dv.checks`, `dv.override`, `dv.supplier_checklist` (the sample list, flagged `sample`), `dv.tax`, `dv.accountant_rules`, `dv.print.*`, `dv.transmittal.*`, `dv.handover.*`, `dv.finance.*`, plus audit labels (`dv_review_saved`, `dv_override_recorded`, `dv_generated`, `dv_updated`, `dv_printed`, `transmittal_printed`, `dv_sent_to_finance`, `dv_handover_recorded`, `dv_receipt_confirmed`, `dv_disbursed`, `dv_returned`, `dv_counter_set`).

---

## 6. Questions for MMS (none blocks the build; defaults above)

| # | Question | Who to ask | Default built |
|---|---|---|---|
| M1 | Can one DV pay several invoices (deliveries) of ONE PO? Ever several POs of one supplier on one DV? | DV team, Accounting | D1: yes to the first, no to the second |
| M2 | Real DV number format, who assigns it, restart each year? Is "V - 25 -" a fund prefix? | Accounting | `V-26-0001`, yearly |
| M3 | Is the "IAR Transmittal" the dated list of DVs (sheet "Transmital") or one sheet per DV? To whom is it addressed (COA? Accounting?) Does it have a number? | DV team | D3: daily batch, no number |
| M4 | The real supplier document checklist: which items are required at the DV step (the old "Transmittal to Procurement" shows OSS, ITR, PhilGEPS, mayor's permit, signed PO, BAC resolution and others); does the system need a "return to Procurement" list for missing documents? | DV team, Procurement | Sample list, `sample` flag, no return list |
| M5 | Override: only the MMS Head? Which gaps may he waive? Must a reason be written? | MMS Head | D6 |
| M6 | Do pending PAR / ICS block payment? | MMS Head, Accounting | D5: waivable block |
| M7 | Tax and retention: are the 1% / 5% / 10% / retention 5% and 1% rules and the type lists right? Who confirms (Accounting)? Does the system compute them or only suggest? | Accounting | Suggest only, editable |
| M8 | The accountant signatory rule (above 500,000) and who "Approved for payment" is | Accounting | `dv.accountant_rules` |
| M9 | Penalty (liquidated damages), retention certification and price differential: should the system compute and print them (the workbook has sheets for them; about 3 DVs in 10 carry a penalty remark)? | Accounting, MMS Head | Not computed; typed as deduction rows; parked |
| M10 | Handover: what exactly is the proof (signed copy, photo, both)? Is the DPU clearance given? Who receives at Finance? | DPU, Finance | D10: optional signed scan, photo off |
| M11 | Finance: who records the ORS/BURS no. (Accounting before the DV?), the Check/ADA data and the JEV no.? Cashier and Accounting one login or two? Return flow? | Finance | D11, one Finance role |
| M12 | The IAR "Complete / Partial" tick: should a PARTIAL acceptance restrict what can be paid? | MMS Head | Not used |
| M14 | Supplier checklist forms (7.1b): are the Competitive Rev. 3, Small Value Rev. 3 and Emergency Rev. 4 lists right? Which items are really required, and are others (Direct Contracting, Negotiated, Shopping) used and needed? Should "if applicable" items become required for some item categories (drugs and medical devices: FDA; equipment: calibration, warranty, training)? | Accounting, DV team | Three lists in `dv.supplier_checklist.forms`; fallback to Competitive; "if applicable" never blocks |
| M15 | Should a PO without a mode of procurement be blocked from a payment review, or use the fallback list? Is the Document Tracking Matrix (Finance Service Division) ever to be kept in the system? | DV team, Finance | Fallback list with a warning; matrix not built |
| M13 | Who exactly does each Part 4 job (names for the job presets) and who covers whom | MMS Head | Dummy users |

---

## 7. Paste at the top of every session

> Attach CONTEXT.md and PROGRESS.md (the latest ones) and `MMS_PO_to_DV_Workflow.pdf` (the final flowchart, Part 4: it wins over the briefing). Also this PHASE-7-PLAN.md.
>
> I'm Vvv, building the MMS Procurement Monitoring System (Laravel + React/Inertia starter kit, TypeScript, Tailwind, Spatie permissions, MySQL) for the Materials Management Section at ZCMC. I'm new to React, so explain React and Inertia parts briefly in plain words.
>
> Rules: (1) Work only on the step named below. Do not change completed steps except where this step needs it. (2) Give complete files with full paths, only new or changed files, and exact PowerShell commands (config:clear, route:clear, wayfinder:generate, npm run build, restart composer dev). (3) Follow CONTEXT.md; if something is missing or conflicts, ask me before guessing. (4) No email: where the flow says "email", fire a Laravel event or record a pending notice only. (5) BEFORE CODING, show me the migration summary, new permissions, routes and rules, and wait for my OK. Tell me before adding a library, a permission or a migration. (6) Tell me which existing tests your change could break, and say so if you changed an existing test. (7) The code may not be run in the session: the first test run can show small errors in the tests, I will paste the output and you fix it; say clearly what was and was not run. (8) At the end give: how to test (what to click, what I should see), the updated PROGRESS.md and CONTEXT.md as find-and-replace blocks, and the files to attach next time. (9) If the chat runs long, stop at a safe point, update PROGRESS.md with what is done and the next micro-step. (10) Environment: Windows, PowerShell, Pest with SQLite; if a test needs a real program (qpdf), use a closed temp file and skip the test when the program is missing. (11) Start your answer with: files used, files changed, files created.
>
> Decisions go up to 63 (62 = payment review, 63 = dashboard), number new ones from 64. Say which existing tests could break and which were or were not run. Show migrations, permissions, routes and rules and WAIT for my OK before coding. Keep every unconfirmed step provisional in config/mms.php, marked in the docs.
>
> Project rules to keep: Controller -> Service -> Repository, Policies and Form Requests; rules in `App\Support\*Rule` classes used by both Policy and Service; every status change through `StatusTransition::apply()`; audit through `App\Support\Audit`; money in centavos through `App\Support\Money`; quantities through `App\Support\Quantity`; locks in a fixed order (PO row first); derived values are computed, never stored; every unconfirmed rule lives in config and carries a `provisional` marker.

---

## 8. Steps

### 7.0 Plan (this file)
**Status: DONE 2026-12-01.** Nothing built. Add the entries of section 10 to PROGRESS.md and CONTEXT.md.

---

### 7.1 Payment review: supplier checklist, readiness checks, MMS Head override

**Status: DONE 2026-12-02 (7.1, then 7.1b: the checklist follows the mode of procurement; small additions: a View button in the "Open reviews" queue and quick-fill buttons on the checklist). Tests: `PaymentReviewTest` 42 passed. Browser check by the user: queue, review page, readiness checks and checklist working; the MMS Head override screen was not reported explicitly. See "Update after 7.1" in section 1 and CONTEXT decision 62. The text below is the original prompt, kept for the record.**

**Dependencies:** Phases 4 to 6 (documents, deliveries, items, property records), section 4 defaults D1, D4 to D7. **No DV exists yet**: the review is the scope and the gate that 7.2 builds on. (Design alternative the session may propose instead: create the DV shell first and attach the review to it; I recommend review first, because the flowchart starts with "Review supplier document checklist".)

**Attach**
- CONTEXT.md, PROGRESS.md, this PHASE-7-PLAN.md, the final flowchart (Part 4)
- `config/mms_access.php`, `config/mms.php`, `routes/web.php`, `AppServiceProvider.php`, the `DvStatus` enum and `StatusModelTest`, output of `php artisan mms:access-matrix`
- PO side: `PurchaseOrder.php`, `PurchaseOrderPolicy.php`, `PurchaseOrderController.php` (the detail props), `PoDocumentChecklist.php`, `PO` `show.tsx` and `po-deliveries-panel.tsx`
- Delivery side: `Delivery.php`, `DeliveryRule.php`, `DeliveryTotals.php`, `DeliveryAmounts.php`, `DeliveryService.php` (`void()`, `panel()`), `DeliveryDocumentService.php`
- Property side: `PropertyOverviewService.php`, `PropertyDocumentRule.php`
- Pattern files: `PropertyPolicy.php`, `PropertyDocumentService.php`, `StatusTransition.php`, `Audit.php`
- The sheets "TRANSMITAL TO PROCUREMENT" and "Main" of the SANITIZED workbook

**Prompt**

> Step 7.1: payment review and MMS Head override. Read CONTEXT.md decisions 2, 7, 17, 20, 48, 49 to 61 and the final flowchart Part 4, and PHASE-7-PLAN.md sections 2 to 6 (defaults D1, D4, D5, D6, D7 are PROVISIONAL: keep them in `config/mms.php`, mark them provisional everywhere).
>
> FIRST, without coding: print what already exists. List the permissions, the `dv-finance` section, the DV job presets (DV Processor, Messenger), the MMS Head and Finance defaults and the `DvStatus` enum, and map PHASE-7-PLAN section 5.2 to the real names. Propose a new permission or section ONLY where nothing fits, and tell me before adding it.
>
> Build the first part of Part 4:
> - A **payment review** for one PO and a chosen set of its deliveries (D1): which deliveries may be chosen (Documents complete, not voided, with an active quantity row, not already on another active review), and the screen "Payment review" reached from the PO page (a button for the DV Processor) and from a queue "Ready for DV review" (derived: verified, open POs that have at least one eligible delivery). Part-delivered POs are allowed (D7); a delivery still "For uploading" is listed with the reason.
> - The **supplier document checklist review** (Part 4 step 1): the reviewer marks each item ok, missing or n/a with an optional note. The list is a SAMPLE in `dv.supplier_checklist` (config, flagged sample). Do not invent required items: start from the sample in section 2.2 of the plan and print what you used.
> - **Readiness checks** (D4) by ONE rule class `PaymentReadinessRule` reading `dv.checks` (key, label, severity block / waivable / warn). Checks: `delivery_documents`, `supplier_checklist`, `has_quantities`, `po_state`, `no_voided`, `property_docs` (D5, reading the 6.2 derived state for the lines of the chosen deliveries), `amount_check` (6.1d, warning). Result per check: pass / fail with the plain reason; overall: ready, blocked, or ready only with override. Derived on every read, never stored.
> - The **override** (D6): the MMS Head's permission only; reason 5 to 500 characters; stores a snapshot of the failed waivable checks; never covers a `block` check; stops covering a check that fails later and was not in the snapshot; audited (`dv_override_recorded`). Policy and Service both use the rule; the Service rechecks under the locks (PO row, then the review, then the delivery rows).
> - Audit log name `dv`. Visible notice on the screens: "Checks and the checklist are provisional, pending MMS confirmation", hidden when `dv.provisional` is false. Admin, Procurement and Inventory Team may not open it.
> - Reading only: no DV, no number, no status change in this step.
>
> BEFORE CODING, tell me and wait for my OK: the mapping of existing permissions and sections, the tables (a review header with the override columns, the review-delivery link, the checklist results), routes, the rule class and config keys, which existing tests could break (probably `StatusModelTest` and the role / permission count tests only if a permission is added), and the lock order.
>
> Tests (prefix `dvrev_`): a delivery of another PO is refused; a "For uploading" delivery is refused and listed with its reason; a delivery already on another active review is refused; each check passes and fails at its boundary; severity `block` cannot be overridden; the override waives only what it snapshots and a later new failure blocks again; the override needs the MMS Head permission and a reason (403 / validation); a voided delivery drops out; 403 for roles without the permission; changing `dv.checks` changes the result without a code change.
>
> Done when: a Processor can open a review for a PO with two complete deliveries, mark the checklist, see the checks and their reasons, the MMS Head can override a waivable failure, nothing else changes, the notice shows, and the tests pass.

---

### 7.2 Generate the DV (record, number, editable amounts, transmittal grouping)

**Dependencies:** 7.1, D1 to D3, D8, D12, D13.

**Attach**
- CONTEXT.md, PROGRESS.md, this PHASE-7-PLAN.md, the final flowchart (Part 4)
- The 7.1 files (list in "Update after 7.1", section 1): `PaymentReadinessRule.php`, `PaymentReviewService.php`, `PaymentReviewPolicy.php`, `PaymentReviewController.php`, `PaymentReview.php`, `PaymentReviewChecklistItem.php`, `PaymentReviewStatus.php`, the four migrations, `routes/web.php`, `pages/payment-reviews/show.tsx`, `po-payment-actions.tsx`, `PaymentReviewTest.php` (the `dvrev_` helpers are the pattern for `dv_` tests)
- `PurchaseOrderController.php` (the `payment` prop) and PO `show.tsx` (the Payments tab goes here)
- `config/dashboard.php` (7.2 removes its "Pending DVs" placeholder and adds the real widget with a test, decision 63)
- IAR numbering pattern: `IarNumberService.php`, `IarSeries`, `IarNumber`, `admin/iar-numbers/index.tsx`; property numbering: `PropertyNumberService.php`, the "Property Numbers" admin screen
- `PurchaseOrder.php`, `Supplier.php`, `Delivery.php`, `DeliveryAmounts.php`, `Money.php`, `DeliveryRule.php`, `DeliveryDocumentRule.php`, `DeliveryService.php`
- `config/mms.php`, `config/mms_access.php`, the `DvStatus` enum, `StatusModelTest`
- Sanitized workbook: sheets "Voucher" (first and second variant) and "Main"

**Prompt**

> Step 7.2: generate the DV. Read CONTEXT.md decisions 2, 9, 17, 20, 46, 59, 61, 62 (payment review) and 63 (dashboard placeholders), the final flowchart Part 4 steps 2 to 3, and PHASE-7-PLAN.md D1 to D3, D8, D12. Provisional defaults stay in `config/mms.php` and are marked.
>
> Build:
> - **Generate DV** from a payment review that is READY (or ready with override). Call `PaymentReadinessRule::evaluate()` in the Policy and again in the Service under the locks (PO row, review row, delivery rows by id); the permission is probably the existing `dv.prepare` (check `config/mms_access.php` first). Keep the review's deliveries, its `checklist_snapshot` (form and revision) and its override snapshot available to the DV record: creates a DV in `draft` with the review's PO and deliveries, prefilled as in D8 (payee snapshot, Fund Cluster, PR / PO / invoice / IAR numbers, gross = sum of the deliveries' typed Amounts, tax type and supply type chosen by the Processor, suggested deductions from `dv.tax`). One active DV per review; a delivery cannot be on two active DVs; one PO per DV.
> - **Numbering (D2)**: copy the IAR / property pattern (suggest, confirm or edit, unique, voided never reused, Admin sets the counter on a "DV Numbers" screen with its own permission and section). SHOW ME the exact format `V-26-0001` and ask before building it.
> - **Edit while draft** (and again after `returned`): fields in D8, deductions as rows (label, amount, source suggested or typed), amount due derived. A difference between gross and the sum of delivery Amounts is a warning only. Every edit audited with old and new values. After the DV leaves draft nothing is editable.
> - **Void a draft DV** with a reason (D12): ask before adding the status `voided` to `DvStatus`; tell me what it changes in `StatusModelTest`.
> - **Transmittal data (D3)**: the table and the rule that a printed DV joins the open transmittal of that day; the list screen "Transmittals". Printing is 7.2b: here only the data and the list.
> - A delivery on an active DV cannot be voided, and cannot be reopened once the DV has left draft: show me the exact change to `DeliveryRule` / `DeliveryService` and the tests it touches BEFORE coding (completed steps are touched only where needed).
> - Page: DV list (search, status filter, ResponsiveList), DV detail with the notice "provisional", PO page gets a "Payments" tab listing its reviews and DVs (read only for roles outside `section.deliveries`).
> - Audit `dv_generated`, `dv_updated`, status changes through `StatusTransition::apply()`.
>
> BEFORE CODING, tell me and wait for my OK: tables and columns (DV header; deduction rows; series; transmittal and its link; snapshot and `rule_provisional` columns), the new permissions or sections, routes, rules, config keys, the `DvStatus` change, the `DeliveryRule` change and every existing test that could break (`DeliveryTest`, `DeliveryDocumentTest`, `StatusModelTest`, permission-count tests).
>
> Tests (prefix `dv_`): boundary of the accountant rule (500,000.00 and 500,000.01) in the prefilled signatory; unique and never-reused numbers; a delivery on two active DVs refused; deliveries of two POs refused; a blocked review cannot generate; an override-ready review can; editing is refused after draft; amount due derived correctly with and without deductions; changing `dv.tax` changes only NEW DVs; 403 for roles without the permission; the delivery void and reopen refusals.
>
> Done when: the Processor generates a DV from a ready review, edits it, sees number and amounts, the Admin sets the counter, a draft DV can be voided and generated again, and the tests pass.

---

### 7.2b Print the DV and the IAR Transmittal, send to Finance processing

**STATUS: DONE 2026-12-06** (see PROGRESS.md "Step 7.2b checks" and CONTEXT.md decision 64). The prompt below is kept as it was written. It was built from the office workbook `VOUCHER_JANUARY_2026.xlsm` (layout only, no names copied) because that was what was at hand.

**Dependencies:** 7.2, the real forms (sanitized workbook), D3, D9.

**Attach**
- CONTEXT.md (decisions 32, 33, 40, 60), PROGRESS.md, this PHASE-7-PLAN.md, the latest `docs/PO-PRINT-SPIKE.md`
- **`SAMPLE_DV_and_Transmittal_Forms.xlsx`** (sanitized by 7.0: fake data, sheets Main, Voucher, Transmital; `SAMPLE_DV_and_Transmittal_layout.pdf` is its print preview) and nothing else from the office workbook and, if possible, its PDF export so the layout can be compared
- The 6.3 print code: `App\Support\Print\*` (`Renderer`, `Html`, `Ab`, `Fonts`, `Paper`, `PropertyFormParts`, `ParForm`, `IcsForm`), `PropertyPrintService.php`, `PropertyPrintController.php`, `PropertyPrintRule.php`, `PropertyPolicy::print`, `PropertyPrintTest.php`, `AmountInWords.php`
- The 7.2 files, `config/mms.php` (`print.*`, `property.print.*`, `dv.*`)

**Prompt**

> Step 7.2b: print the DV and the Transmittal, then send the DV to Finance processing. Read CONTEXT.md decisions 40, 60 and the 7.2 decision and the flowchart Part 4 steps 4 to 5.
>
> Reuse the dompdf stack (no new library). First open the DV sheet and the Transmital sheet and show me, per form, the fields you will fill, the fields left empty and how the voucher variants (plain and with retention) become ONE layout (D9). Fields the system does not hold print EMPTY, never invented: Responsibility Center, MFO/PAP, accounting entries (B), cash available and the other C wording as printed, the signatures, Check/ADA and receipt of payee (E), JEV No. Amount in words by `AmountInWords`. Paper A4 (config). The Head of the Accounting Unit and the approver come from `dv.accountant_rules` and config. Ask only if it blocks the build; otherwise state your assumption.
>
> Build: `GET` routes for the DV PDF and the Transmittal PDF (`?download=1`), generated every time and NOT stored; a print rule (not for a voided DV; a DV needs a passing readiness result or a valid override, checked again at print time); audit events `dv_printed` and `transmittal_printed`; a printed DV joins the open transmittal of the day (D3); Print and Download buttons on the DV page. Then the explicit button **"Send to Finance processing"** (permission of the DV Processor, only after at least one print): re-run `PaymentReadinessRule` under the locks, then `StatusTransition::apply()` draft to for_finance_processing, set the printed and sent times, fire the event `DvSentToFinanceProcessing` and record a pending notice for "email files and transmittal to COA" (no email, decision 9).
>
> BEFORE CODING, show me the new routes, permissions (if any), config keys and rules, and wait for my OK. Tell me which existing tests could break.
>
> Tests (prefix `dvprint_`): the PDF contains the DV number, payee, PO and invoice numbers, gross, deductions, amount due and the signer names; the Transmittal lists the day's DVs and a returned DV shows RETURN; page count of a long Transmittal with `App\Support\Qpdf::pageCount` (skip when qpdf is missing); 403 for roles without the permission; a voided DV is refused; sending without a print is refused; sending re-checks readiness (a file voided after generating blocks it; a valid override lets it through); the status becomes For Finance Processing and a pending notice exists.
>
> Done when the printed pages look like the real forms with the right data, the status changes only on the explicit button, and the tests pass.

---

### 7.3 Handover, Finance processing, disbursement or return, and closing the PO

**STATUS (2026-12-08): split in two, both DONE (7.3b built 2026-12-08).** 7.3a (everything below EXCEPT the Payments tab and the dashboard and next-step display) is DONE. 7.3b is the display part: see "7.3b prompt" at the end of this section. The text below is the original 7.3 plan, kept for the record.

**Dependencies:** 7.2b, D10, D11, D13.

**Attach**
- CONTEXT.md, PROGRESS.md, this PHASE-7-PLAN.md, the final flowchart (Part 4 and Flow C)
- All DV files from 7.1 to 7.2b, `DvStatus`, `StatusTransition.php`, `Audit.php`
- `PurchaseOrderService.php`, `PurchaseOrder.php` (`isClosed()`, `open()`), `DeliveryService.php` (the `syncClosed()` TODO in `void()`), `DeliveryTotals.php`
- `PoDocumentService.php` and `UploadPoDocumentRequest` (the file-upload pattern for the handover scan), `config/mms.php`, `config/mms_access.php`

**Prompt**

> Step 7.3: finance processing. Read CONTEXT.md decisions 7, 9, 17, 20 and the flowchart Part 4 steps 6 to 8 (step 8 is flagged TBD: build on the provisional defaults D10, D11, D13 in config and mark them).
>
> Build:
> - **Handover** by the Messenger (D10): date and time, the Finance person who received it (typed), remarks, optional scan of the signed copy (private disk, same checks as other uploads, qpdf where it applies), photo upload behind `dv.handover.photo_enabled` (default false). Record only; no status change. Audit `dv_handover_recorded`.
> - **Confirm receipt** by Finance: `StatusTransition` for_finance_processing to received_by_finance (manual button; the eSignature is not built). Audit.
> - **Mark payment disbursed** (Cashier / Finance): received_by_finance to payment_disbursed with the payment data of D11 (Check/ADA no., date, bank and account, optional OR no. and date and JEV no.; required fields in `dv.finance.*`).
> - **Return with remarks** (Finance): reason 5 to 500 characters, to `returned`; the DV Processor then edits it as a draft (back to draft by the existing move) and sends it again (7.2b); the transmittal row shows RETURN. Event `DvReturned` (no email).
> - **`PurchaseOrderService::syncClosed()`** (D13): build it now with the rule of D13 and call it in the same transaction after a DV is disbursed, a DV is returned or voided, a delivery is voided or reopened, and (prepared, finished in 8.1) a PO is cancelled or terminated. Remove the TODO in `DeliveryService::void()`. `closed_at` is set and cleared by this method only. Tell me which existing tests it could change (`PurchaseOrderTest`, `DeliveryTest`, PO list "Closed" view tests) BEFORE coding.
> - PO page "Payments" tab shows each DV with status, amount due, and a paid / unpaid mark per delivery (derived). The PO list "Closed" view now fills from real data.
> - Visible provisional notice on these screens.
>
> BEFORE CODING, tell me and wait for my OK: tables (handover, payment data columns), permissions (Messenger and Finance: map to existing names first), routes, rules, the exact `syncClosed()` rule, and the existing tests that could break.
>
> Tests (prefix `dvfin_`): each transition and its permission (403 for the wrong role); a reason is required for return; disbursed needs the required payment fields; a returned DV goes back to draft and can be sent again; the handover scan is stored and a photo is refused while the switch is off; `syncClosed()`: a fully delivered PO closes after all its DVs are disbursed, stays open while one delivery is unpaid, reopens when a DV is returned or a delivery is voided, a cancelled PO with nothing delivered closes at once; nothing is written to `closed_at` anywhere else.
>
> Done when: the Messenger records a handover, Finance confirms and disburses or returns, a returned DV can be fixed and resent, a fully delivered and fully paid PO appears in the Closed list, and the tests pass.

**7.3b prompt (display part of 7.3; attach list in `PROMPT-7.3b.md`)**

> Step 7.3 is mostly done (7.3a). Now do 7.3b: (1) the PO page "Payments" tab: each DV with its status, handovers, payment data and the return reason, and a paid / unpaid mark per delivery (derived); also let the PO progress bar steps "IAR transmittal" and "Finance" (`po-flow.ts`) use the DV facts instead of staying grey. (2) The dashboard widgets "DV processing status" and "Pending Finance returns" (follow "Wiring a placeholder later" in PHASE-9-PLAN.md); ask me about "PO and DV summary". (3) The 7.3 steps in `NextStepRule` (Messenger handover, Finance confirms receipt, Cashier disburses, DV Processor reopens a returned DV), one case and one test each, with the facts passed from the controller that already builds the page. Show me the plan first and wait for my OK.

---

## 9. Order to follow

1. Section 1 "Before 7.1" checklist (done) and "Before 7.2" checklist.
2. Send section 6 (M1 to M13) to MMS, Accounting and the DPU, so the final answers can replace the defaults by changing the config.
3. 7.1 (done), then 7.2, then 7.2b, then 7.3, each in its own chat with a fresh PROGRESS.md and CONTEXT.md. 7.2b needs the sanitized workbook; it can wait while 7.3 is built, but 7.3 needs "For Finance Processing" to exist, so 7.2b comes first unless you move the status button into 7.3.
4. After each step: update PROGRESS.md and CONTEXT.md, run `php artisan test`, and tick the box only after the tests pass and you have checked it in the browser.
5. Not in Phase 7 (parked, section 6 M9): penalty / liquidated damages computation, retention certification, price differential, "return to Procurement" list, emailing COA (Phase 11), dashboard widgets for Pending DVs (Phase 9).

---

## 10. Text to add after 7.0 (planning only; SUPERSEDED: `UPDATES-7.1-9.1.md` contains these entries together with 7.1 and 9.1)

**PROGRESS.md.** In the header add: "Step 7.0 (Phase 7 plan) DONE 2026-12-01: PHASE-7-PLAN.md written, nothing built. Next: 7.1." Change the Phase 7 heading to "Phase 7: Part 4, DV and Finance (plan: PHASE-7-PLAN.md)" and the list to: `[x] 7.0 Plan`, `[ ] 7.1 Payment review and MMS Head override`, `[ ] 7.2 Generate the DV`, `[ ] 7.2b Print the DV and the Transmittal, send to Finance processing`, `[ ] 7.3 Handover, Finance, disbursement or return, syncClosed()`. Under Open questions add: "2026-12-01 (Phase 7): M1 to M13 of PHASE-7-PLAN.md section 6 are open; every Part 4 step is built on provisional defaults kept in `dv.*` of `config/mms.php`."

**CONTEXT.md.** Under "Assumptions to confirm" add one bullet: "Part 4 (2026-12-01, planning only): built on PROVISIONAL defaults D1 to D13 of PHASE-7-PLAN.md: a DV pays one PO and one or more of its complete deliveries; number `V-26-0001`; the IAR Transmittal is a dated list of DVs; readiness checks with severities in `dv.checks`; pending property documents are a waivable block; the MMS Head overrides waivable checks only, with a reason and a snapshot; tax, retention and accountant figures are suggestions from the office workbook, to be confirmed by Accounting; handover = optional signed scan, photo off until DPU clears it; Finance confirms, the Cashier disburses or Finance returns; `syncClosed()` closes a PO when it is fully delivered (or cancelled) and every delivery with quantities is on a disbursed DV." Do NOT add a numbered decision for the plan: decision 62 is the first one built in 7.1 (done).
