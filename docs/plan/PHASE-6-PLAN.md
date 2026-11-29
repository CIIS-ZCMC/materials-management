# PHASE-6-PLAN: Part 3, monitoring and property documents

**Updated 2026-11-29 (Phase 6 complete: 6.3 built and checked, Sub-PAR user typed by hand).** Earlier update 2026-11-27 (after step 6.2 and the real PAR and ICS forms). First written 2026-11-25 (after step 5.3). **Updated 2026-11-25 (after step 6.1 was built and checked) and 2026-11-26 (after step 6.1e: statuses, test numbers and decision numbers)** with: the 6.1b revision (one delivery = one IAR = one set of quantities), provisional defaults that unblock 6.2, and the decision to leave roles and permissions as they are until the real MMS staff are set up.
Replaces Phase 6 of DEVELOPMENT-GUIDE.docx (written 2026-11-12, before Phases 4 and 5 existed).
Sources: DEVELOPMENT-GUIDE.docx, PHASE-4-PLAN-after-4.4.md, PHASE-5-PLAN.md, and the project files as they stand now (CONTEXT.md decisions 1 to 54, PROGRESS.md).
Where this file differs from the guide, this file wins. Same use as before: one step per chat, attach CONTEXT.md and PROGRESS.md (updated after the previous step) plus the files listed.

---

## 1. Where we are

| Step | Status | Result |
|---|---|---|
| 5.0 | Done | `personnel` directory behind `PersonnelDirectory` (roles `inspector`, `end-user`, `property-custodian`). Decision 44. |
| 5.1 | Done | IAR numbering, three series. Decision 46. |
| 5.2 | Done | `deliveries` and `delivery_signatories`: the delivery HEADER (Invoice #, IAR #, Fund Cluster, Amount in centavos, date received, signatories). One delivery = one IAR. Decision 47. |
| 5.3 | Done | DR, OR, IAR files per delivery, completeness gate ("Mark complete" / "Reopen for uploading"), combined PO PDF, IAR window audit event. Decision 48. |
| 6.1 | **Done 2026-11-25** | `delivery_items`, running totals, over-delivery, void, derived PO progress. DeliveryItemTest 29 passed, DeliveryTest 38, DeliveryDocumentTest 24, browser check by the user: working. Decisions 49 to 54. |
| 6.1b | **Done 2026-11-26** (browser check by the user; decision 55) | One delivery = one IAR = one set of quantities. Details in 6.1b below (kept for the record). |
| 6.1c, 6.1d | **Done 2026-11-26** (browser check by the user; decision 56) | Front-end polish (Record another delivery button, Quantity delivered column, note instead of the Update button) and amount checks (warnings only). Not described below; see PROGRESS.md. |
| 6.1e | **Done 2026-11-26** (tests and browser check by the user; decision 57) | Recording a delivery on a PO that is already fully delivered: soft warning by default, config switch `delivery.allow_after_full` (env `MMS_DELIVERY_AFTER_FULL`) to block it. Not described below; see PROGRESS.md. |
| 6.2 | **Done 2026-11-27** (tests and browser check by the user; decision 59) | Equipment decision and property records (PAR / Sub-PAR / ICS) on PROVISIONAL defaults kept in config. `PropertyDocumentTest` 29 passed (279 assertions). Details in 6.2 below (kept for the record). |
| 6.3 | **Done 2026-11-29** (PropertyPrintTest 11 passed; PAR and Sub-PAR PDFs seen in the browser; decisions 60 and 61) | Printable PAR, Sub-PAR and ICS on A4, from the real forms. The Sub-PAR user is typed by hand (decision 61). Details in 6.3 below (kept for the record). |

Numbers to remember: 41 permissions (`property.manage-numbers` is the new one, Admin only), CONTEXT.md decisions run to 59 (the next new one is **60**), the Encoder preset holds `delivery.encode`, `delivery.upload-docs`, `documents.void`; the PO Reviewer preset holds `delivery.update-items`; the Inventory Team preset holds `equipment.decide`, `par.generate`, `ics.generate`. Property numbers are guessed as `PAR-26-0001`, `SPAR-26-0001`, `ICS-26-0001` (config `property.numbering.prefixes`) until MMS gives the real format.

**Before 6.3 (5 minutes):** make sure the latest `PROGRESS.md` and `CONTEXT.md` (decisions up to 59) are in the project and attached. The full `php artisan test` was last run on 2026-11-26 (only the 3 known kit failures accepted); run it once and record the numbers in PROGRESS.md.

---

## 2. What changed since the guide was written

| Guide text (Phase 6) | What exists now | Change to the prompt |
|---|---|---|
| 6.1: "linked to a delivery batch. Create delivery_items." | Built (decisions 49 to 54). | Done. 6.1b adjusts one rule (below). |
| 6.1: "Derive the PO status from the numbers." | `DeliveryProgress` is derived by `DeliveryTotals`, never stored; `verified` shows the progress label. | Done. Unchanged by 6.1b. |
| 6.2: threshold from config. | `config/mms.php` has `property.par_threshold` = 50000 and `property.ics_min_value` = 1000, both provisional. The comments in `config/mms_access.php` still quote the briefing's 50,000 rule. | Build on the provisional rule of section 4 (Q4). Fix those comments. |
| 6.2: "Inventory Team step". | Preset `inventory-team` holds `equipment.decide`, `par.generate`, `ics.generate`, but NO `delivery.*` permission, so it is OUTSIDE `section.deliveries` (decision 44). `item_categories.is_equipment` exists. | 6.2 needs its own section (for example `property`) and its own routes. |
| 6.2: "Sub-PAR naming the actual user from the personnel directory." | The directory has the roles `end-user`, `inspector`, `property-custodian`. | Default: `end-user` (Q6). |
| 6.3: "blank scans or PDFs of the hospital's forms". | dompdf, fonts, `App\Support\Print\*`, `AmountInWords`, the audit pattern (`po_printed`) and the print controller/policy/rule pattern exist from 4.6. Decision 40: generated and downloaded only. | Reuse that code. Do not start a second print stack. |

---

## 3. Carry-over notes (do not lose them)

1. **Section gate.** Admin, MMS Head, Finance and Procurement are outside `section.deliveries`; they see totals and history on the PO Deliveries tab only. The Inventory Team is also outside it (6.2 needs its own section).
2. **Auto-reopen interplay (settled in 6.1, decision 50).** Items already entered stay counted when a delivery is reopened (including the 5.3 auto-reopen); adding or voiding items waits until the delivery is "Documents complete" again.
3. **`syncClosed()`** is still not built (steps 7.3 and 8.1). Its TODO stays in `DeliveryService::void()`. Totals are computed from rows, never stored, so nothing in Phase 6 makes it harder.
4. **Lock order.** Everywhere: PO row first, then delivery row.
5. **Rules are classes** (`PoDocumentRule`, `DeliveryRule`, `DeliveryDocumentRule`, `DeliveryItemRule`): they return a block reason or null; the Policy and the Service both call them (the Service again under locks). A new property rule (6.2) follows the same pattern.
6. **Status changes** only through `StatusTransition::apply()`. Audit through `Audit::log()` with labels added to `config/mms.php`.
7. **Test helper prefixes in use:** `delivery*`, `ddoc_`, `po_doc_*`, `po_types_*`, `ditem_` (6.1 tests; check the real prefix in `DeliveryItemTest`), `ditem2_` (6.1b), `damt_` (6.1d), `dfull_` (6.1e). New tests use a new prefix (pick another for 6.2).
8. **Open from Phase 5:** Advance Notice Letter placement; Q4 of Phase 5 (name of the downloaded combined PDF); Q5 of Phase 5 (required supporting documents, default DR, OR, IAR); the IAR window has no consequence (log and event only).
9. **Known gaps kept:** the deliveries list does not use `useLiveSearch` / `PaginationBar`; the PO Documents tab shows the file type as small grey text.
10. **Real data.** Never attach real office files. IAR scans and the real sequencing sheet stay out of chats; use sanitized samples.
11. **Environment.** Windows, PowerShell, Pest. Code is written without running it, so the first test run may show small errors in the tests themselves: paste the output and the session fixes it. Tests use SQLite; the `deliveries` foreign-key migration skips SQLite.
12. **Roles and permissions are left as they are (decision of 2026-11-25).** All current users are dummy users. Before go-live, ask the real MMS staff what each person does and set their job presets then. The system already allows a user to hold more than one job (CONTEXT.md, access rules), so a colleague can cover an absent staff member by adding a job, and the audit log records the change. Open question (already in PROGRESS.md and CONTEXT.md): who records the delivery (IAR number, documents) and who enters the quantities, and who covers for whom. Today: the Encoder records the delivery and files, the PO Reviewer enters the quantities (`delivery.update-items`). Do NOT change permissions in 6.1b.
13. **Delivery after full (step 6.1e, decision 57).** Built as a soft warning with the switch `delivery.allow_after_full` (env `MMS_DELIVERY_AFTER_FULL`, default true). Open question for MMS: after a PO is fully delivered, can the supplier still deliver more (over-delivery) and should it get a new IAR? If not, set `MMS_DELIVERY_AFTER_FULL=false` in `.env` and run `php artisan config:clear`. Only adding a delivery is blocked; editing, voiding and item entry are not.

---

## 4. Questions, with the defaults we will build on

### 6.1 (all built; kept for the record)

| # | Question | Built as |
|---|---|---|
| Q1 | Which deliveries accept delivered items? | Only a `complete` delivery. Items stay counted if it is reopened. |
| Q2 | What is the date on each item line? | Built as a date per line. **Superseded by 6.1b**: the row date comes from the delivery's date received. |
| Q3 | Over-delivery? | Needs a tick and a reason (5 to 500 characters); audited and badged. No new permission. |

### 6.2 and 6.3: PROVISIONAL defaults (build now, confirm with MMS later)

These are NOT final. They are built so that MMS's final answer is a configuration change, not a rewrite.

| # | Question | Provisional default | How it stays easy to change |
|---|---|---|---|
| Q4 | PAR / ICS rule (briefing: above 50,000 = PAR + Sub-PAR, at or below = ICS; flowchart: PAR mandatory for equipment, ICS from 1,000, below 1,000 neither, remarks mandatory) | Combine them. Equipment with unit price **above 50,000** gets a PAR plus Sub-PAR. Equipment from **1,000 up to and including 50,000** gets an ICS. Below **1,000** neither applies and remarks are mandatory. | The limits are read only from `config/mms.php` (`property.par_threshold`, `property.ics_min_value`, or a `property.bands` list if the session finds that cleaner; it tells me which before coding). One rule class is the only place that applies them. A flag `property.provisional` = true. |
| Q5 | Who generates PAR / Sub-PAR / ICS | The Inventory Team (`equipment.decide`, `par.generate`, `ics.generate`, already in its preset). | A permission can be added to any user at any time. |
| Q6 | Where the Sub-PAR "actual user" comes from | The personnel directory, role `end-user`. | One constant. |
| Q7 | Numbering of PAR, Sub-PAR, ICS | Reuse the IAR pattern of step 5.1: the system suggests the next number, staff confirm or edit, the database rejects duplicates, voided numbers are kept and never reused, the Admin sets the starting counter. One series per document type per year. Prefix, padding and the series list live in config. | Config only. The session must show the format and ask before building it. |
| Q8 | (still provisional) Printed forms stored or only generated? Paper? | Generated and downloaded only (as the printed PO, decision 40), paper `bond` as in `print.paper` (`a4` available). | One config value. Only matters for 6.3. |

**Safeguards that apply to every provisional default**
1. **Snapshot on each record.** Each property record stores the unit price, the document type and band that applied, and a `rule_provisional` marker. When MMS changes the rule, existing records stay as they are; only new decisions use the new limits.
2. **Wrong record = void and reissue.** Use the existing pattern (void with a reason, then create the right document). No in-place edit.
3. **A visible notice** on the property screens: "Thresholds and numbering are provisional, pending MMS confirmation." The notice disappears when `property.provisional` is set to false.
4. **Boundary tests:** 999.99, 1,000, 50,000 and 50,000.01. Changing the config breaks a test on purpose, so the change is noticed.
5. **Open questions stay open.** Q4 to Q8 stay in PROGRESS.md "Open questions" as "built on provisional defaults, confirm with MMS". One thing to verify with Accounting or the Inventory Team: that 50,000 is the right line (probably the PPE line under the current COA rules; not verified) and that the 1,000 floor is correct.

---

## 5. Paste at the top of every session

> Attach CONTEXT.md and PROGRESS.md (updated after the previous step).
>
> I'm Vvv, building the MMS Procurement Monitoring System (Laravel + React/Inertia starter kit, TypeScript, Tailwind, Spatie permissions, MySQL) for the Materials Management Section at ZCMC. I'm new to React, so explain React and Inertia parts briefly in plain words.
>
> Rules: (1) Work only on the step named below. Do not change completed steps except where this step needs it. (2) Give complete files with full paths, only new or changed files, and exact PowerShell commands (config:clear, route:clear, wayfinder:generate, npm run build, restart composer dev). (3) Follow CONTEXT.md; if something is missing or conflicts, ask me before guessing. (4) No email: where the flow says "email", fire a Laravel event or record a pending notice only. (5) BEFORE CODING, show me the migration summary, new permissions, routes and rules, and wait for my OK. Tell me before adding a library, a permission or a migration. (6) Tell me which existing tests your change could break, and say so if you changed an existing test. (7) The code may not be run in the session: the first test run can show small errors in the tests, I will paste the output and you fix it; say clearly what was and was not run. (8) At the end give: how to test (what to click, what I should see), the updated PROGRESS.md and CONTEXT.md (new decision numbers start at **58**) as find-and-replace blocks; PROGRESS.md and CONTEXT.md were already updated for the planning on 2026-11-25, so only add what the step builds, and the files to attach next time. (9) If the chat runs long, stop at a safe point, update PROGRESS.md with what is done and the next micro-step. (10) Environment: Windows, PowerShell, Pest with SQLite; if a test needs a real program (qpdf), use a closed temp file and skip the test when the program is missing. (11) Start your answer with: files you used, files changed, files created.
>
> Project rules to keep: Controller -> Service -> Repository, Policies and Form Requests; rules in `App\Support\*Rule` classes used by both Policy and Service; every status change through `StatusTransition::apply()`; audit through `App\Support\Audit`; money in centavos through `App\Support\Money`; quantities through `App\Support\Quantity`; PO row locked before delivery row; derived values are computed, never stored (decision in 1.4).

---

## 6. Steps

### 6.1 Update delivered items (running totals)

**Status: DONE 2026-11-25.** See CONTEXT.md decisions 49 to 54 and PROGRESS.md. The original prompt was removed from this file because it is built; the one rule that changes is handled by 6.1b.

---

### 6.1b One delivery = one IAR = one set of quantities (revision of 6.1)

**Status:** DONE 2026-11-26 (kept for the record; do not run it again).

**Why.** An MMS staff member who processes POs said: every delivery comes with its own documents and gets its own new IAR number. Example: Potato, ordered 1,000, first delivery 500. The second delivery must be a NEW delivery record with a NEW IAR, its own quantity and its own documents. In the system, a PO Reviewer who opens delivery #1 and clicks "Update delivered items" can add the next 500 inside delivery #1, so both rows sit under the first IAR. Decision 49 allowed this ("a line may arrive on several dates inside one delivery") and Q2 gave each row its own date. That does not match the real process. Phases 4 and 5 are NOT reopened: 5.2 already supports many deliveries per PO, each with its own IAR (reserved at save, locked afterwards, duplicates rejected) and its own files.

**Dependencies:** 6.1 (built), 5.2, 5.3.

**Attach**

- CONTEXT.md, PROGRESS.md
- The 6.1 code: `DeliveryItem.php`, `DeliveryItemRule.php`, `DeliveryItemService.php`, `DeliveryItemRepository.php` and its interface, `DeliveryItemController.php`, `SaveDeliveryItemsRequest.php`, `DeliveryTotals.php`, `Quantity.php`, `DeliveryPolicy.php`, `DeliveryService.php` (`panel()`, `void()`)
- React: `resources/js/pages/deliveries/items/create.tsx`, `resources/js/pages/deliveries/show.tsx`, `resources/js/components/deliveries/{delivery-items-panel,delivery-line-history,po-deliveries-panel,po-progress-badge,delivery-types.ts}`
- Tests as patterns and to update: `DeliveryItemTest.php`, `DeliveryTest.php`, `DeliveryDocumentTest.php`
- `config/mms.php`, `routes/web.php`

**Prompt**

> Step 6.1b: one delivery = one IAR = one set of quantities (revision of step 6.1). Read CONTEXT.md decisions 47 and 49 to 54 first.
>
> WHY: every real delivery has its own IAR, quantity and documents. Today a PO Reviewer can add the next 500 of a line inside the first delivery, so two real deliveries share one IAR.
>
> WHAT TO CHANGE (6.1 only; do not touch 5.1, 5.2 or 5.3 logic):
> 1. One quantity per PO line per delivery. A delivery may have at most ONE ACTIVE `delivery_items` row per PO line. Saving a second active row for the same line in the same delivery is refused with a clear message: "This line already has a quantity on this IAR. Void it and enter it again, or record a new delivery with a new IAR." Enforce it in `DeliveryItemRule` / `DeliveryItemService` under the existing locks (PO row, then delivery row) and in the form. A voided row does not count, so a corrected line can be entered again. Do NOT add a unique database index (voided rows share the same line).
> 2. Remove the per-row date input from the Update delivered items form. The row's `delivered_on` is set from the delivery's `date_received` (no migration; keep the column). Existing rows keep their dates. Keep the rules that the date is not in the future and not before the PO date by relying on the delivery's own date checks (tell me if a check is lost).
> 3. Make the screen explain the process. Delivered items panel on the delivery page: show the IAR number in the heading and a short note: "One IAR = one delivery. If more items arrive later with a new IAR, record a new delivery from the PO page." Show a "Record another delivery" link to `deliveries.create?purchase_order=ID` ONLY to users who hold `delivery.encode`; others see the note without the link ("Ask the Encoder to record it"). PO page, Deliveries tab: add the IAR number and delivery status to each history row, grouped by delivery, so 500 / 300 / 200 appear as three IARs with the running total. The totals logic (`DeliveryTotals`) stays the same.
> 4. Do NOT change permissions, sections, PO status, totals or over-delivery logic. The Encoder still records the delivery and files; the PO Reviewer (`delivery.update-items`) still enters quantities. Do NOT add quantities to the 5.2 form. (Roles are dummy for now and will be confirmed with the real staff later; see PHASE-6-PLAN section 3, note 12.)
>
> 5. Existing rows that already break the rule (two active rows for one line in one delivery, for example dummy delivery 26-7017 with 500 and 200) stay as they are; the rule only blocks NEW saves. Do not migrate or void them. Tell me how the panel shows them, and that they still count in every total.
>
> BEFORE CODING, tell me and wait for my OK: the exact rule change, which existing tests change and why, and whether any route or prop changes.
>
> Pest tests (new prefix `ditem2_`) and rerun `DeliveryItemTest`, `DeliveryTest`, `DeliveryDocumentTest`: a second active row for the same line in the same delivery is refused and the first stays; after voiding the first row the line can be entered again; two deliveries of one PO, 500 then 300 (different IARs), give totals 500 / 800 and progress "Partially delivered", a third of 200 gives "Fully delivered"; existing `DeliveryItemTest` cases that saved two rows for one line in one delivery are updated to the new rule (tell me which and why); the "Record another delivery" link shows only with `delivery.encode`; the row date equals the delivery's date received.
>
> Deliver: files changed, short command list (migrate is not needed; `wayfinder:generate` and `npm run build` probably are), CONTEXT.md decision 55 (supersedes the "same line on several dates inside one delivery" part of decision 49 and the date part of Q2), and a PROGRESS.md entry. Ask before inventing anything not listed here.

**Baseline (2026-11-25, run by the user before 6.1b):** `DeliveryItemTest` 29 passed (341 assertions), `DeliveryTest` 38 passed (230), `DeliveryDocumentTest` 24 passed (158). Any failure after 6.1b comes from this change.

**Existing tests that will probably need a change** (guessed from the test names; the session must say which it changed and why):
- "it shows the right totals and progress after each save of 500, 300 and 200 pieces of 1,000": if it saves all three in one delivery, it becomes three deliveries with three IARs.
- "it keeps each line on its own date in one save": the per-row date goes away, so this is replaced.
- "it refuses a delivery date in the future or before the PO date": the date now comes from the delivery's date received, so the check moves to the delivery tests (or stays only where it still applies).
- "it counts every delivery of the PO in the running total of a line": should keep working; check it.
- "it keeps items counted when the delivery is reopened...", the void-row tests and "it voids a row with a reason...": may fail if they add several rows for one line in one delivery.
- Possibly "it sends the update form, the delivery panel, the PO tab and the PO list badge their numbers" (props change) and "it hides the Update button and says why..." (new note and link).

**What the screens look like today (browser check 2026-11-25):** the update form says "Tick each PO line that arrived, then type the quantity delivered today and its date" and has a "Delivery date" field; the delivery page shows delivery 26-7017 with two rows under one IAR (500 and 200) and an Update button. 6.1b removes the date field, rewords that text, adds the "One IAR = one delivery" note and (for `delivery.encode`) the "Record another delivery" link. The old rows of 26-7017 stay and still count.

**How I will check it (to put in PROGRESS.md):** record delivery A (IAR 1) for a PO, upload DR/OR/IAR, mark complete, enter 500 of a 1,000 line as the PO Reviewer; try to enter another 500 on the same delivery and see the refusal; record delivery B (new IAR), complete it, enter 500 there; the PO Deliveries tab shows two IARs and totals 500 then 1,000 "Fully delivered"; void the first row and enter it again.

---

### 6.2 Equipment decision and property records

**Status:** DONE 2026-11-27 (decision 59; PropertyDocumentTest 29 passed, 279 assertions; browser check by the user: working). Built on the provisional defaults of section 4 (Q4 to Q7); the prompt below is kept for the record. **Dependencies:** 6.1, 6.1b, 6.1c, 6.1d and 6.1e, 5.0 (personnel directory), section 4 defaults.

**Attach**

- CONTEXT.md, PROGRESS.md, the briefing PDF pages 8 and 9, `MMS_PO_to_DV_Workflow.pdf` (Part 3)
- Models: `ItemCategory.php`, `Item.php`, `PoItem.php`, `PurchaseOrder.php`, `Delivery.php`, `DeliveryItem.php`; the personnel files from 5.0 (`PersonnelDirectory`, `LocalPersonnelDirectory`, `PersonData`, `PersonnelController`, `PersonnelPolicy`)
- `config/mms.php` (the `property.*` keys), `config/mms_access.php` (presets `inventory-team`, `po-reviewer`; the `sections` list), `AppServiceProvider.php`, `routes/web.php`
- `IarNumberService.php`, the IAR models and the IAR numbers admin screen (the numbering pattern), `Audit.php`, `StatusTransition.php`, `DeliveryTotals.php`
- A reference module for list pages and pickers: `delivery-form.tsx`, `personnel-picker.tsx`

**Prompt**

> Step 6.2. Read CONTEXT.md (Part 3 notes, decision 44 about the personnel directory and the Inventory Team, decision 19 about the category flag, decisions 49 to 55 about delivered items) and the final flowchart.
>
> MMS has NOT given the final rule yet. Build on these PROVISIONAL defaults, keep them in configuration, and mark them provisional everywhere:
> - **Rule:** for equipment, unit price ABOVE 50,000 = PAR plus Sub-PAR; from 1,000 up to and including 50,000 = ICS; below 1,000 = neither, with mandatory remarks / justification. Read the limits only from `config/mms.php` (`property.par_threshold`, `property.ics_min_value`, or a `property.bands` list if cleaner; tell me which before coding) and add `property.provisional` = true. One rule class (for example `PropertyDocumentRule`) is the only place that applies them. Correct the comments in `config/mms_access.php` that still quote the 50,000 rule.
> - **Who:** the Inventory Team (`equipment.decide`, `par.generate`, `ics.generate`). It is outside `section.deliveries`, so propose a `property` section and its routes.
> - **Sub-PAR user:** chosen from the personnel directory, role `end-user`.
> - **Numbering:** reuse the IAR pattern of step 5.1 (system suggests, staff confirm or edit, the database rejects duplicates, voided numbers kept and never reused, Admin sets the starting counter, one series per document type per year, prefix and padding in config). Show me the exact format you propose and ask before building it.
>
> BEFORE CODING, tell me and wait for my OK: the migrations (property document tables; one header table or three; per delivered line; status; numbering columns), new permissions or sections, the rule class and config keys, and where the numbering lives.
>
> Build: for each delivered line (from 6.1), decide "Equipment?" (default from `item_categories.is_equipment`, editable by the person who generates, recorded with a reason when it differs from the category). For equipment apply the rule to the unit price and create the PAR (and Sub-PAR with the actual user) or the ICS; below the ICS limit neither applies and remarks are mandatory. Each property record SNAPSHOTS the unit price (centavos), the document type and band that applied, and a `rule_provisional` marker, so a later change of the limits never rewrites old records. A wrong record is voided with a reason and reissued, never edited. Show a visible notice on the property screens ("Thresholds and numbering are provisional, pending MMS confirmation") that disappears when `property.provisional` is false. Create the tables, a "Property documentation pending" list (delivered equipment lines without their document), audit, and tests. Existing flows must not change.
>
> Tests (new helper prefix): boundary cases 999.99 (neither, remarks required), 1,000 (ICS), 50,000 (ICS), 50,000.01 (PAR + Sub-PAR); changing the config limits changes the result for NEW decisions and leaves old records untouched; numbering is unique and a voided number is never reused; 403 for roles without the permission; the Sub-PAR user must be an active `end-user` of the directory; the equipment flag override needs a reason; a voided delivery or voided delivered row is not offered for a property document.
>
> Done when: the examples above give the right document, numbering is unique, permissions return 403, the provisional notice shows, and the tests pass.

---

### 6.3 Printable PAR, Sub-PAR, ICS

**Status:** DONE 2026-11-29 (decisions 60 and 61). The prompt below is kept for the record.

**Dependencies:** 6.2 (decision 59), the two Excel forms, Q8 (default: generated and downloaded only, paper A4 because the forms are set to A4; `print.paper` is `bond` for the PO, so the session proposes a per-form value).

**What the real forms look like** (read from the Excel files; the session must open them again)

- **PAR** (`ZCMC-F-MM-01_-__PAR_Rev2.xlsx`, sheet "SubPAR", print area A1:I52, portrait, A4, 30 merged ranges). Header: Republic of the Philippines / Department of Health / ZAMBOANGA CITY MEDICAL CENTER / Dr. D. Evangelista St., Sta. Catalina, Zamboanga City, 7000. Title PROPERTY ACKNOWLEDGMENT RECEIPT. Lines: Entity Name (ZAMBOANGA CITY MEDICAL CENTER), Fund Cluster, PAR No. Table: Quantity | Unit | Description | Property Number | Date Acquired | Amount, 22 item rows (rows 15 to 36). Bottom: "Received by" and "Issued by", the PAR signature block (Signature of Accountable Officer Over Printed Name, Position/Office; issuer printed as OMIBERTO P. PABLO JR / Supervising Administrative Officer), a Sub-PAR block (signature, Position/Office, Date). Footer: (Adopted from Goverment Accounting Manual : Appendix 71), spelling as on the form.
- **ICS** (`ZCMC-F-MM-04_-_ICS_Form_Rev2.xlsx`, sheet "Sub-ICS Template", print area A1:L62, portrait, A4, 96 merged ranges). Same header. Title INVENTORY CUSTODIAN SLIP. Lines: Entity Name, Fund Cluster, ICS No. Table: Quantity | Unit | Amount (Unit Cost, Total Cost) | Description | Inventory Item No. | Est. Useful Life (Year), with an "x--x--x" end marker after the last row. A Note line. "Received by" with the ICS signature block, "Received from" OMIBERTO P. PABLO JR. / SUPERVISING ADMINISTRATIVE OFFICER - MMS, and a "Sub-ICS" signature block. Footer: (Adopted from Goverment Accounting Manual: Appendix 59).
- **Data the system does not hold:** Fund Cluster, Property Number, Inventory Item No., Est. Useful Life. Print them EMPTY (never invented) unless MMS names the source. Date Acquired is probably the delivery date (confirm). Quantity, unit, description, unit cost, total cost, document number, Sub-PAR user (name, position) and the issuer come from the 6.2 records and the PO line.
- **Open points to ask MMS** (the session asks me only if it blocks the build, and prints what it assumed): is the PAR and Sub-PAR one sheet printed twice (the sheet is called "SubPAR") or two layouts; one form per delivered line (as built in 6.2) or per unit; the real number format; where the four empty fields come from; whether signed scans are attached later.

**Attach**

- CONTEXT.md (decisions 32, 33, 40, 45 and 59), PROGRESS.md, this PHASE-6-PLAN.md, the latest `docs/PO-PRINT-SPIKE.md`
- **The two real Excel forms** (the PDFs of them too if you can export, so the layout can be compared)
- The 4.6 print code: `app/Support/Print/*` (Form13, Paginator, Renderer, Html, Fonts, Paper, Config and the others), `PoPrintService.php`, `PoPrintController.php`, `PoPrintRule.php`, `PurchaseOrderPolicy::printOrder`, `AmountInWords.php`, the print tests, the fonts folder reference, `public/images/zcmc.png`
- The 6.2 files: `PropertyDocument.php`, `PropertyDecision.php`, `PropertyDocumentType.php`, `PropertyDocumentRule.php`, `PropertyPolicy.php`, `PropertyDocumentService.php`, `PropertyOverviewService.php`, `PropertyDocumentController.php`, `resources/js/pages/property-documents/show.tsx`
- `config/mms.php` (the `print.*` and `property.*` keys), `config/mms_access.php`, `routes/web.php`

**Prompt**

> Step 6.3. Build print-ready PAR, Sub-PAR and ICS that match the two attached real Excel forms (layout, fields, signature areas, header, footer text), reusing the dompdf stack of step 4.6 (fonts, `Renderer`, `Html::lines()` with a fixed line height, own pagination). Do not add a new library. Fill the fields from the system data; the fields the system does not hold (Fund Cluster, Property Number, Inventory Item No., Est. Useful Life) print empty, never invented; the issuer name and position are config values. No budget stamp.
>
> First open the Excel forms and show me, per form, the fields you will fill, the fields left empty, and how a PAR and its Sub-PAR are laid out (one or two pages). Ask only if it blocks the build; otherwise state your assumption.
>
> Approvals I give: paper A4 as the forms are set (a config value); the printed document is only generated and downloaded, as decision 40 (provisional until MMS confirms, Q8); permission = reuse `par.generate` and `ics.generate` (the Print button follows the same permission as issuing that type). Audit every generation with a new event (for example `property_printed`, labels in `config/mms.php`), subject the document. Voided documents are refused. Tell me which existing tests could break. Show me a description or screenshot of how each page prints.
>
> BEFORE CODING, show me the new routes, permissions (if any), config keys and rules, and wait for my OK. New decision numbers start at 60.
>
> Tests: the generated PDF contains the document number, item, unit price, total and the signer names; page count for a long item list (use `App\Support\Qpdf::pageCount`); 403 for roles without the permission; a voided or non-existent document is refused.
>
> Done when printed pages look like the real forms with the right data and the tests pass.

---

## 7. Order to follow

1. Section 1 "Before 6.3" checklist.
2. (6.1b, 6.1c, 6.1d and 6.1e are done.)
3. **6.2 is done** (2026-11-27). Send Q4 to Q8 and the open points in 6.3 to MMS, so the final answers can replace the defaults by changing the config.
4. **6.3 is done** (2026-11-29). Next: Phase 7, in its own chat, starting with a plan (PROMPT-PHASE-7.md). If it gets blocked, the next unblocked work is Phase 7 (7.1 checklist review and MMS Head override, 7.2 DV, 7.3); read its rows in the guide's "Changes in the final flowchart" table first. Phase 6 does not block 7.1.
5. After each step: update PROGRESS.md and CONTEXT.md, run `php artisan test`, and tick the box only after the tests pass and you have checked it in the browser.
