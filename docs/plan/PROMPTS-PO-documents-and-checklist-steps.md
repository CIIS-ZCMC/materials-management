# PROMPTS 4.8a to 4.8j: send back to Procurement, PO checklist, checklist lists, page marking, linking uploads to the checklist, payment review

**UPDATE 2026-12-23:** 4.8e Batch 1 (Parts 1 and 2) is DONE and tested (CONTEXT decision 79). Batch 2 (Parts 3 and 4) is DONE and tested 2026-12-23 (decision 80; Part 5 is DONE and tested 2026-12-23 (decision 81). 4.8i is DONE and tested 2026-12-24 (decision 82). 4.8f is DONE 2026-12-25 (decision 83). The next free decision number is 84.

Written 2026-12-17 after the MMS Head's suggestions; REVISED 2026-12-18 after a talk with an MMS staff member of the DV Team and three real scanned checklists (see "What changed on 2026-12-18" and the Appendix). 4.8a and 4.8b are DONE (2026-12-17) and 4.8c is DONE (2026-12-20, CONTEXT decision 77; the next free decision number is 78). **UPDATE 2026-12-22:** 4.8d is DONE (2026-12-21, CONTEXT decision 78; the next free decision number is 79). After the MMS Head saw the system on 2026-12-22, the old 4.8e was REVISED and moved to its own file `PROMPT-4.8e-bundle-and-checklist-link.md` (Rev 3 only, Guarantee Letter, auto-OK from page marks, red indicator, two upload ways, Submit gate). The Send Back changes are the new step 4.8i and the rest of the old 4.8e (order of pages, late papers) is step 4.8j. 4.8e to 4.8f are not built; 4.8g and 4.8h are optional. Use ONE new chat per step, in this order: 4.8e, 4.8i, 4.8j, 4.8f (4.8c and 4.8d are done). Check CONTEXT.md for the next free decision number first.

All remaining steps share these rules (they are repeated inside each prompt):
- The MMS Head's questions are still unanswered (file `MMS-Questions-PO-Workflow-Changes.docx`), and the new questions at the end of this file too. Everything below is PROVISIONAL: keep each choice in config or one small place, tell the user which defaults you chose, and add them to "Assumptions to confirm" in CONTEXT.md.
- Nothing new may BLOCK a user. Warn, never stop (except what already blocks today). EXCEPTION (2026-12-22): the MMS Head wants Submit to MMS blocked while a required paper is not identified (step 4.8e, behind a config switch).
- User friendliness is the main goal: few clicks, sensible defaults, plain words, no codes in the screens.
- Every step: evaluate first (no code), wait for the user's approval, then build. Tests in a new file with the prefix named in the step; php -l on every file; hand-over: NO zip (since 2026-12-21 the user copies the code from the chat): every new file in full, every changed file in full when under about 250 lines, otherwise exact find-and-replace blocks; PowerShell commands (`npx tsc --noEmit`, not npm scripts: the project has no `types` or `lint` script); PROGRESS.md and CONTEXT.md paste blocks.

## What changed on 2026-12-18 (read this first)

The DV Team's way of working, as explained by an MMS staff member: the office form ZCMC-F-ACCTG-06 ("Checklist for Alternative Procurement") has TWO halves. The LEFT half ("Purchase Order") is the Procurement checklist: Procurement ticks the papers it attached to the PO bundle. The RIGHT half ("Payment") is for Accounting / the Disbursement Voucher team. The scanned left half travels inside the PO bundle. The DV Team only checks that the papers ticked on the Procurement checklist match the papers really attached (details, amounts, signatures).

What this means for the plan:
1. The 4.8b PO checklist used the list that was read from the RIGHT half. It must follow the LEFT half (three forms, see the Appendix). The payment review keeps the right half.
2. "Document types" must not become 30 upload types. Keep few FILE types (PO Bundle, Procurement Checklist scan, single paper, others). The papers on the checklist become the PAPER KINDS used to mark what is inside a file and to link a paper to its checklist line. One source of truth: the checklist items.
3. Page marking (old 4.8c) becomes "mark what is inside a file": the list of checklist lines with ONE "Pages" box per line ("1-3" or "2, 9-10"). The papers in a real bundle are NOT in checklist order (confirmed by the user on 2026-12-18), so the marking must work in any order and allow a paper in two places. Each checklist line then gets a "Go to page" button, which is exactly the DV Team's checking job. After marking, one click can tick the found papers OK on the checklist, so Procurement does not tick twice.
4. No automatic classification by reading the pages (no OCR) and no automatic change of the chosen file type: scans are poor, one sample was stored upside down, and a wrong guess would silently mislabel papers. Instead: a hint when a file has more than 10 pages. Assisted marking stays a parked idea (4.8h).
5. The two checklists stay separate in PURPOSE (Procurement's papers vs Accounting's payment papers), but they are LINKED by data: the payment review shows the Procurement checklist with Go-to-page buttons and starts from it where the lines map to each other.

Always attach for every step: CONTEXT.md, PROGRESS.md (latest), PHASE-9-PLAN.md (for `NextStepRule`), `MMS_PO_to_DV_Workflow_FINAL.pdf`.

---

## Step 4.8a: Send back to Procurement (instead of escalate to Admin) - DONE 2026-12-17

### Attach
- `app/Enums/PurchaseOrderStatus.php`, `app/Support/StatusTransition.php`
- `app/Http/Controllers/PurchaseOrderController.php`, `app/Services/PurchaseOrderService.php`, the PO Policy and the PO rule class (find with `findstr /s /i /m "sendBack escalate" app\*.php`, attach every file it lists)
- `app/Support/NextStepRule.php`, `app/Services/DashboardService.php` (or wherever the dashboard queue counts "escalated" POs: find with `findstr /s /i /m "escalated" app\*.php resources\js\*.tsx`, attach everything it lists)
- `config/mms.php` (status labels, audit labels), `config/mms_access.php`
- `resources/js/pages/purchase-orders/show.tsx` and the components that show the Escalate and Send back buttons and the Escalated banner
- tests that mention escalate or send back: `findstr /s /i /m "escalate send-back" tests\*.php`

### Prompt
```
Step 4.8a of the MMS project: "Send back to Procurement". Read CONTEXT.md decisions 12, 17, 26 and 31 first.

Today the PO Reviewer ESCALATES a PO with a mistake to the Admin; the Admin or Procurement (po.edit) can then send it back to "uploaded". The MMS Head wants the normal way to be: the Reviewer sends the PO BACK TO THE SENDER (Procurement) with a note, Procurement corrects and edits it and submits it again.

Evaluate first (do not code yet) and wait for my approval, then build:
1. Reuse the existing status machine where possible: rename the "Escalated" status to "Returned to Procurement" in labels ONLY (keep the stored value `escalated` unless a migration is clearly better; justify). The Reviewer's button is "Send back to Procurement" and a REASON (min 5 characters) is required, saved on the PO and shown as a banner on the PO page and in the PO list status. Procurement (po.edit or the upload permission) corrects the PO and presses Submit to Reviewer again; it returns to the Reviewer queue. No limit on the number of returns; the history (audit) shows each return with its reason.
2. Keep the Admin route as a BACKUP only (BizBox-source POs cannot be edited here, Procurement may be absent): say how it is shown so it does not look like the normal path.
3. Update `NextStepRule`, the dashboard widgets and counts, the What's new feed, the PO list filter and every label that says "Escalated" or "Escalate to Admin" (screens, audit text, tests). Search the whole project for the word.
4. Permissions: prefer NO new permission (the Reviewer already holds the escalate permission; check). If a rename of a permission is cleaner, say so and do NOT do it without my approval.
5. Tests: prefix `sendback_`, in a new test file. Run php -l on every file.

Give complete files in the project folder structure in ONE zip, exact PowerShell commands, how to test, and updated PROGRESS.md and CONTEXT.md paste blocks (decision 75). Say which choices are PROVISIONAL.
```

---

## Step 4.8b: PO checklist (Procurement fills it in, the Reviewer adjusts it, the payment review reads it) - DONE 2026-12-17

### Attach
- `app/Models/PaymentReview.php`, `app/Models/PaymentReviewChecklistItem.php`
- `app/Support/PaymentReadinessRule.php` (see `checklistFor()` and the checks that read the checklist), `app/Services/PaymentReviewService.php`, its controller, requests and Policy
- the migrations of `payment_reviews` and `payment_review_checklist` (find with `dir database\migrations | findstr /i "payment"`)
- `config/mms.php` (the `dv` / `payment` checklist forms by mode of procurement, `checklist_is_sample`)
- `app/Support/PoDocumentChecklist.php`, `app/Services/PoDocumentService.php`, `app/Http/Controllers/PoDocumentController.php`
- `app/Http/Controllers/PurchaseOrderController.php` (the PO page data, `nextStep()`), `app/Support/NextStepRule.php`
- `resources/js/pages/purchase-orders/show.tsx`, `resources/js/components/purchase-orders/po-documents-panel.tsx`, the payment review checklist component (find with `findstr /s /i /m "checklist" resources\js\*.tsx`)
- tests: `tests/Feature/PaymentReviewTest.php` and `tests/Feature/PoDocument*Test.php`

### Prompt
```
Step 4.8b of the MMS project: the supplier-document checklist starts at the PO. Read CONTEXT.md decisions about the payment review (step 7.1, the checklist by mode of procurement), 31 and 74 first.

Today the checklist (item states ok | missing | na, plus a note) is filled in only at the PAYMENT REVIEW (`payment_review_checklist`, keyed by the review). The MMS Head wants: (1) PROCUREMENT marks each item BEFORE "Submit to Reviewer"; (2) the REVIEWER can correct any item and flag items with a remark; Procurement sees what the Reviewer changed; (3) the payment review READS the final checklist from the PO instead of starting again.

Evaluate first (no code) and wait for my approval, then build. My recommendation:
- A new table on the PO (for example `po_checklist_items`: purchase_order_id, item_key, label, state, note, set_by, plus the Reviewer's `review_state`, `review_note`, `reviewed_by`). Procurement's mark and the Reviewer's mark are BOTH kept; the FINAL state is `review_state ?? state` (derived, never stored twice). Items shown with a small "Changed by the Reviewer" tag and the remark.
- The items come from the same form as the payment checklist (follows the PO's mode of procurement, `PaymentReadinessRule::checklistFor()` logic moved or shared so there is ONE source). Item keys must stay the same so old payment reviews still work.
- An unfinished checklist is only a WARNING at Submit ("checklist not completed") and a note for the Reviewer; never a block.
- Who may mark on Procurement's side: whoever holds the PO upload permission (no new permission unless unavoidable); who may adjust on the Reviewer side: the holder of the review permission. Say which exact permissions.
- The payment review: show the PO checklist as the starting point (a snapshot is saved on the review as today, so a later change does not rewrite history); the person doing the payment review may still change an item, but a REASON is required and recorded in the audit. Existing payment reviews with their own saved checklist must keep working (migrate or fall back: say which).
- A paper that arrives after the PO was verified: Procurement or the Reviewer may update the checklist with a reason (audited).
- NextStepRule: Procurement's step text mentions the checklist when it is not done; the Reviewer's step mentions "checklist changed".
- Keep screens simple: one list, each row with three clear choices (OK, Missing, N/A) and an optional note; no extra pages.

Rules: provisional choices go in config or one small place; add them to "Assumptions to confirm" in CONTEXT.md; no migration beyond the one new table (plus a data copy only if you can justify it); tests prefix `pochk_` in a new file; keep PaymentReviewTest passing (it is 44 tests, 659 assertions). php -l on every file.

Give complete files in the project folder structure in ONE zip, exact PowerShell commands, how to test, and PROGRESS.md and CONTEXT.md paste blocks (next decision number).
```

---

## Step 4.8c: The Procurement checklist lists (left half of the office forms) and the paper kinds - DONE 2026-12-20

### Attach
- Everything `findstr /s /i /m "PoChecklist" app\*.php resources\js\*.tsx tests\*.php` lists, `app/Support/PaymentReadinessRule.php`, `app/Services/PaymentReviewService.php`
- `config/mms.php` (the `dv` / checklist forms and `print.procurement_modes`), `app/Enums/PoDocumentType.php`, the `documents` block of `config/mms.php`
- `resources/js/components/purchase-orders/po-checklist-panel.tsx`, `po-document-upload-form.tsx`, `po-documents-panel.tsx`
- the three scans `CHECKLIST_MPO_26-09-0713_...pdf` (Competitive Rev 3), `CHECKLIST_MPO_26-07-0539_...pdf` (Small Value Rev 3, stored upside down), `CHECKLIST_MPO_26-07-0498_...pdf` (Small Value Rev 2)
- this file (the Appendix has the three lists already typed)

### Prompt
```
Step 4.8c of the MMS project: the Procurement checklist follows the LEFT half of the office form ZCMC-F-ACCTG-06. Read "What changed on 2026-12-18" and the Appendix of PROMPTS-PO-documents-and-checklist-steps.md, and CONTEXT.md decisions 75 and 76, first.

Today the PO checklist (step 4.8b) uses the list that was read from the PAYMENT half of the form. The Procurement half is a different list, with three forms: Competitive (Rev 3), Small Value (Rev 3) and Small Value (Rev 2, still used on some POs of July 2026).

Evaluate first (no code) and wait for my approval, then build. My recommendation:
- A new config block (for example `mms.procurement_checklists`): per form a key, label, form number, revision, effectivity date, footnote texts and items [key, label, required, maps_to]. `maps_to` = the key of the matching line of the PAYMENT checklist, or null (see the end of the Appendix; propose the mapping, I will confirm). Keep a `is_sample` flag like `checklist_is_sample`, true until MMS confirms the lists and which lines are required.
- Which form a PO uses (assumptions of 2026-12-18, all PROVISIONAL): the mode of procurement picks the form (Competitive -> Competitive; Small Value -> Small Value; Emergency Cases -> Small Value, because the Competitive form is about bids; unknown or empty mode -> Competitive); the revision follows the PO date against the effectivity date printed on the form (PO date on or after July 21, 2026 -> Rev 3; before it -> Rev 2 where a Rev 2 exists; Competitive has only Rev 3 for now, used for every date). The panel says why ("Form chosen by the mode: Small Value, Rev 3") and has a small dropdown to pick another form or revision. Keep the effectivity dates and the mode-to-form map in config. Store the choice in ONE nullable column on purchase_orders (the only migration), audited, changeable until the PO is closed. Changing the form keeps the marks of lines that exist in both forms (same key) and says what happens to the others.
- The PO checklist panel (4.8b) switches to this list. Keys, states, reasons and the "latest change counts" rule stay as they are. Check whether the PO checklist rows saved so far are only demo data; if so, no data migration (say what you found).
- The PAYMENT checklist keeps its own list (the right half). Its pre-fill from the PO checklist (4.8b) must keep working through `maps_to`: a mark on a line with a map fills the mapped payment line; lines without a map are not pre-filled. PaymentReviewTest and PoChecklistTest must keep passing (adjust only what the list change requires).
- A single "Remarks" box on the PO checklist (the form has one), optional, audited, shown to everyone who can open the PO.
- File types (decision on "document types"): do NOT add one upload type per paper. Keep few types: "PO Bundle" (label: all papers in one file), "Procurement Checklist" (the scanned form: rename the label of `supplier_document_checklist`, keep the key), the other existing types. The checklist lines are the PAPER KINDS used later (4.8d, 4.8e). Say if the `documents.types` list and the "required types" count need a change.
- Show the form name and revision above the list ("Checklist for Alternative Procurement: Small Value, Rev 3, effective July 21, 2026").

Rules: provisional choices in config; add to "Assumptions to confirm"; tests prefix `pclist_` in a new file (form by mode, change of form, keys kept, payment pre-fill through maps_to, remarks, old payment reviews unchanged); php -l on every file.

Give complete files in the project folder structure in ONE zip, exact PowerShell commands, how to test, and PROGRESS.md and CONTEXT.md paste blocks (decision 77).
```

---

## Step 4.8d: Mark what is inside a file, by pages per paper (was 4.8c) - DONE 2026-12-21

### Attach
Everything from step 4.8c plus the files that step produced (its zip), and:
- `app/Models/PoDocument.php`, `app/Support/PoDocumentOrder.php`, `app/Services/PoDocumentService.php`, `app/Services/PoConsolidatedPdfService.php`, `app/Support/Qpdf.php`, `app/Http/Controllers/PoDocumentController.php`, the PO document Policy, `routes/web.php`
- the viewer component (go-to-page buttons, decision 39), `po-documents-panel.tsx`, `po-checklist-panel.tsx`
- `docs/PDF-MERGE.md`, tests: `findstr /s /i /m "PoDocument" tests\*.php`
- a real test PDF with about 20 pages (a real scanned bundle; its papers are not in checklist order)

### Prompt
```
Step 4.8d of the MMS project: mark what is inside a file, using the Procurement checklist. Read "What changed on 2026-12-18" of the prompts file and CONTEXT.md decisions 28 to 31, 37 to 41, 76 and the decision of step 4.8c first.

Procurement scans many papers into ONE PDF ("PO Bundle"). The Reviewer and the DV Team then check that the papers ticked on the Procurement checklist are really in the bundle. Automatic recognition of pages is NOT wanted (poor scans, pages stored upside down, privacy, wrong guesses) and the chosen file type is NEVER changed by the system. The marking is only information about the file; the PDF itself is never changed.

Evaluate first (no code) and wait for my approval, then build. My recommendation:
- A new table (for example `po_document_sections`: po_document_id, paper_key, from_page, to_page, sort). `paper_key` = a line of this PO's Procurement checklist (step 4.8c) or "other". Per file: no overlap, inside the page count (read it with `Qpdf::pageCount()`, store if missing). Page numbers refer to THAT file; page numbers in the combined PDF are DERIVED (offset), never stored. Voiding or replacing a file removes its sections (say so in a message).
- Available on ANY file of 2 or more pages (not only "PO Bundle"). A hint, never a block and never a change of type: when a file has more than `documents.contents_hint_pages` pages (config, default 10) and no marking, the file row says "This file has N pages. Mark what is inside?".
- The papers of a real bundle are NOT in checklist order (the user checked real bundles), so do NOT use a "starts on page" design. The editor "What is inside this file?" lists the PO's checklist lines (lines marked N/A are left out) in form order, each with ONE text box "Pages" that accepts "4-6" or "2, 9-10" (a paper may sit in two places). Beside it: a Preview button that opens the viewer at the first page, and a live line "Pages not marked yet: 7, 8, 15" so the user can see what is left. Pages that belong to no checklist line can be given to "Other papers". Evaluate this against (a) one row per range with a paper dropdown and (b) page thumbnails with tick boxes, and tell me which is fastest for a bundle of 20 to 30 pages; thumbnails are NOT required in this step.
- Rules: no overlap, inside the page count, per file; ranges typed in any order are stored sorted; one paper may have several ranges.
- After saving, an optional one-click "Mark the papers found in this bundle as OK on the checklist" (it only changes lines that are not marked yet, shows how many it will change, and is audited like a normal checklist save). Marking a section NEVER changes a checklist mark by itself. Reason: the paper form is still ticked by hand and the scanned copy is still attached, so this step must not add a second round of ticking.
- A button "Use the same layout as the last PO" is LOW value now (bundles differ in order); only build it if it is cheap, and say so.
- The PO page shows a CONTENTS list ("Purchase Order: pages 1 to 4") with Go-to buttons, and the documents panel can filter by paper.
- Marking is optional and never blocks Submit or anything else. Permission: the same one that uploads PO documents (plus the Reviewer, say which exact permissions); no new permission unless unavoidable. Audit every save.
- The combined PDF build stays UNCHANGED in this step (4.8e changes it).

Rules: provisional choices in config; add to "Assumptions to confirm"; tests prefix `bundle_` in a new test file (page-range parsing such as "1-3, 9", overlap, outside the page count, one paper in two places, unmarked pages, voided file removes sections, the "mark found papers OK" button changes only unmarked lines, hint threshold, go-to-page data on the checklist, permission); php -l on every file; run the route-name rule of CONTEXT.md for Wayfinder.

Give complete files in the project folder structure in ONE zip, exact PowerShell commands, how to test, and PROGRESS.md and CONTEXT.md paste blocks.
```

---

## Step 4.8e (REVISED 2026-12-22): link "Mark what is inside" and single-paper uploads to the checklist

The old 4.8e was replaced after the MMS Head's comments of 2026-12-22. The full prompt, his comments, the attach list and the questions are in **`PROMPT-4.8e-bundle-and-checklist-link.md`**. Summary: Rev 3 only (Rev 2 removed); Guarantee Letter becomes a required paper; saving page marks marks the checklist paper OK automatically; a red "not identified yet" indicator for required papers; two upload ways (one PDF with several papers, or one paper per file) that feed the SAME checklist; Submit to MMS disabled until every required paper is identified (N/A exempt), behind the switch `MMS_REQUIRE_PAPERS_TO_SUBMIT`. The order of pages and late papers moved to step 4.8j below.

---

## Step 4.8f: The payment review reads the Procurement checklist (DV side)

### Attach
Everything about the payment review (see 4.8b's list), the files of steps 4.8c to 4.8e (their zips), `resources/js/pages/payment-reviews/show.tsx`, `config/mms.php` (`dv.checks`).

### Prompt
```
Step 4.8f of the MMS project: the DV side of the checklists. Read "What changed on 2026-12-18" of the prompts file and CONTEXT.md decisions 76 and the decisions of steps 4.8c to 4.8e, and the payment review decisions of step 7.1, first.

The DV Team checks that the papers ticked on the Procurement checklist match the papers attached to the PO (details, amounts, signatures). The Procurement checklist and the Payment checklist stay SEPARATE in purpose, but the payment review must make that check easy.

Evaluate first (no code) and wait for my approval, then build. My recommendation:
- A read-only block at the top of the payment review: "Procurement checklist" (form name and revision, x of y required OK, the lines marked Missing, the Remarks, a link to the scanned checklist file). Each line has the "Go to page N" button of step 4.8d when it has one. One button "All papers match" confirms the whole block; a line is flagged only for an exception, with a short note ("amount differs", "unsigned"). Twenty "Matches" clicks would be too slow. Notes are saved on the review; they never block.
- The Payment checklist stays the right half of the form (its own lines). The right half repeats almost every Procurement line in its final form (see the Appendix), so the DV Team re-checks all of them plus the payment-only lines; the block above covers the repeated ones. Keep the pre-fill from the PO checklist through `maps_to` (step 4.8c) for the lines that map; evaluate whether the pre-fill still adds value next to the new block, or whether it should be dropped, and recommend.
- A new payment check "procurement_checklist" in `dv.checks`: it only WARNS when a required Procurement line is Missing or not marked ("Procurement checklist: 2 required papers missing"). It never blocks; the MMS Head override keeps working. Say how it behaves for POs whose checklist was never filled (old POs): no warning, only "not filled".
- The review snapshot keeps what the block showed when the review started (so a later change on the PO does not rewrite it), as the checklist snapshot does today.
- NextStepRule: the DV Processor's step mentions the Procurement checklist ("Check the papers against the Procurement checklist").

Rules: provisional choices in config; add to "Assumptions to confirm"; tests prefix `dvchk_` in a new file; PaymentReviewTest and PoChecklistTest must keep passing; php -l on every file.

Give complete files in the project folder structure in ONE zip, exact PowerShell commands, how to test, and PROGRESS.md and CONTEXT.md paste blocks.
```

---

## Step 4.8g (optional): rotate a wrongly scanned file

One of the sample scans was stored upside down (180 degrees). Idea: a "Rotate" action per file (90, 180, 270 degrees, with qpdf `--rotate`), done by Procurement or the Reviewer while the PO accepts documents, audited, the combined PDF rebuilt. Photos already follow the phone rotation (step 4.2); PDFs do not. Write this prompt only when the user asks for it; evaluate rotating the whole file against single pages.

## Step 4.8h (parked): assisted marking by reading the pages

Not planned. Revisit only when the DV Team still finds marking too slow after 4.8d and 4.8e. Conditions: suggestions only (never an automatic change), a local reader on the server (no document leaves the hospital network), pages in any rotation, Filipino and English text, the user confirms every suggestion, and a measured hit rate on at least 20 real bundles before it is switched on.

## Step 4.8i (later, small): Send Back to Procurement changes

Not written yet; the assumptions are in section 5 of `PROMPT-4.8e-bundle-and-checklist-link.md`: the PO checklist shows OK / With Comments / N/A (no Missing button; a missing paper is the automatic red "not identified yet" warning; the stored value stays `missing`, only the label changes, read from config), "With Comments" asks for a note and does not count as identified, the payment review checklist is unchanged, and the Send Back modal lists the papers not identified or marked With Comments as a checklist the Reviewer ticks. Wait for the MMS Head's answer to question 2 of that file before building.

---

## Step 4.8j (later): order of pages and late papers (the rest of the old 4.8e, was 4.8d)

NOTE 2026-12-22: the "single paper" upload choice and the paper dropdown of the old text below are now built in step 4.8e (a single-paper file is a file with ONE section row spanning all its pages). This step keeps only the ORDER of pages ("paper groups", move up/down per item) and the LATE papers after Verified. Re-read the prompt below with that in mind and use the tests prefix `grp_`.

### Attach
Everything from steps 4.8d and 4.8e plus the files those steps produced, and the reorder code (permission `documents.reorder`, decisions 38 and 39) with its tests.

### Prompt
```
Step 4.8e of the MMS project: extra uploads and the order of pages. Read "What changed on 2026-12-18" of the prompts file and CONTEXT.md decisions 28 to 31, 37 to 41, 76 and the decisions of steps 4.8c and 4.8d first.

Example: pages 1 to 3 of the Purchase Order were marked inside the PO Bundle; page 4 was forgotten and is uploaded later as a new file. It must be placed AFTER pages 1 to 3 of the same paper, automatically. The user can still move it earlier.

Evaluate first (no code) and wait for my approval, then build. My recommendation:
- The upload form gets, next to the file types of step 4.8c, a "Single paper" choice with a dropdown of THIS PO's checklist lines ("Which paper is this?"). Evaluate this against the existing type dropdown and tell me the friendliest version. A single paper is a whole file with a paper kind.
- ITEM = a whole file (with or without a paper kind) or one marked section (page range) of a file. Bundles are NOT in checklist order, so do NOT sort the combined PDF in checklist order. Recommended order ("paper groups"): items of the same paper kind sit together; the groups keep the order in which each paper FIRST appears in the combined PDF (so the order of the bundle the DV Team knows is kept); a new single paper, or a new section, gets the NEXT position inside its paper group; a paper that does not appear yet goes at the end in upload order. qpdf builds the slices (`--pages file 1-3 file2 1-z`): reuse `Qpdf` and test with a real file; keep the build atomic as today. Items with no paper kind (old files, unmarked bundles, "other") keep EXACTLY today's order, so old POs do not change. Evaluate this against plain upload order (today) and tell me the friendliest default; add `documents.order` in config = "groups" or "upload".
- Move up / move down on each item (not drag and drop), same permission rules as today's reorder plus: Procurement before Submit, the Reviewer after (say which permissions). The CONTENTS list of 4.8d is the place where the order is managed ("will appear in the combined PDF in this order").
- Rebuild the combined PDF after every change, as today. Say what happens to "Go to page" buttons (derived from the new order).
- LATE PAPERS after Verified: today documents are locked after Verified (add, void, replace). Evaluate allowing ADD ONLY after Verified, with a required reason, by Procurement or the PO Reviewer, placed at the end of its paper, audited, shown in the History, with a warning on the PO that the bundle changed after verification. Void and Replace stay locked. Recommend yes or no and say what the MMS Head must decide.
- Voiding an item removes it from the order and the PDF; positions close up.

Rules: provisional choices in config; add to "Assumptions to confirm"; tests prefix `grp_` in a new test file: automatic next position, a section plus an upload in one paper, move up and down, old POs unchanged (use the existing tests as the regression), void closes the gap, the combined PDF page count equals the sum of the items, late add with reason and without; php -l on every file.

Give complete files in the project folder structure in ONE zip, exact PowerShell commands, how to test, and PROGRESS.md and CONTEXT.md paste blocks.
```

---

---

## After all steps
- Update `docs/PDF-MERGE.md` and the user manual text if one exists.
- Update the interview file with the answers the MMS office gave.

## Questions to ask the MMS Head and the DV Team (add the answers to "Assumptions to confirm")

**New questions of 2026-12-22** (required papers per Rev 3 form, Submit to MMS label, the 25 checklist modes, OSS threshold, inspector and supplier lists, Missing versus With Comments): see section 4 of `PROMPT-4.8e-bundle-and-checklist-link.md`. **Superseded 2026-12-22:** the Rev 2 versus Rev 3 assumption below is dropped; use ONLY Rev 3.

Answered by the user on 2026-12-18:
- Are the papers of a bundle in the checklist order? NO, they differ from bundle to bundle. (Changed the marking design of 4.8d and the page order of 4.8e.)
- Does the digital checklist replace the ticking on the paper form? NO for now: the scanned copy is still attached; maybe in the future. (So the digital checklist stays optional, never blocks, and 4.8d offers a one-click "mark found papers OK" to avoid ticking twice. Option for the future: print the form from the system with the marks.)

Assumed for now (the user said: "whatever you recommend"), to confirm with the MMS Head:
- Emergency Cases use the Small Value form. Revision by PO date against the effectivity date printed on the form (Rev 3 from July 21, 2026; Rev 2 before it; Competitive has only Rev 3).
- The DV Team re-checks every Procurement paper that the Payment half repeats (almost the whole Procurement list, with "signed" or "conformed" versions of some) plus the payment-only lines. Mapping by matching label (Appendix); "Notice to Proceed (Unsigned)" has no match.

Still open:
1. Which lines of each form are required, and which are only "if applicable"? (The Appendix guesses from the printed words.)
2. Are papers added after Verified (a late guarantee letter or a corrected scan) allowed, and who may add them?
3. How many pages does a typical bundle have (the hint uses 10)?
4. Is the Remarks box of the paper form needed in the system (step 4.8c adds one, optional)?

## Appendix: the Procurement checklist lists, typed from the three scans (2026-12-18)

**2026-12-22:** the Rev. 2 list below is NO LONGER USED (the MMS Head: use only Rev. 3). It stays here as a record of what was typed.

Form ZCMC-F-ACCTG-06-G, left half "Purchase Order". Handwriting on the scans: a tick, "N/A", and a Remarks box. Which lines are required is a GUESS (everything is required except lines that say "if applicable", "for stocking", "(Consulting)", "(Infra)" or are FDA lines); MMS confirms.

**Competitive, Rev. 3, effectivity July 21, 2026** (from PO 26-09-0713). Footer: GPPB Resolution No. 06-2026 dated 3 February 2026; Section 27, 34 and 54.2 of RA No 12009; FDA Circular (FC) No. 2021-002-A, FC No. 2024-003.
1. Purchase Order (PO)
2. BUR's/OBR's
3. Stock Position (for stocking)
4. Delivery Schedule (if applicable)
5. COA Transmittal
6. FDA-Certificate of Product Registration (for Drugs and Meds); Certificate of Medical Devices Registration (for Medical Supplies, Equipments and Instruments)
7. FDA-License to Operate (for Drugs and Meds, Medical Supplies, Equipments and Instruments)
8. PhilGEPS Certificate of Registration (Platinum)
9. Omnibus Sworn Statements (OSS)
10. Mayor's/Business Permit (for expired permits an old permit and receipt for renewal can be attached)
11. BAC Resolutions
12. Abstract of Bids
13. Sealed Bids
14. Purchased Request (PR)
15. Certification as to Availability of Funds (CAF)
16. Philgeps posting of Invitation to bid
17. Website posting of Invitation to Bid
18. PhilGEPS Posting of Award
19. Notice to Proceed (Unsigned)
20. Notice of Award (Signed)

**Small Value, Rev. 3** ("Checklist for Alternative Procurement: Small Value (P2,000,000.00 below)", same footer; from PO 26-07-0539, the scan is stored upside down)
1. Purchase Order (PO)
2. BUR's/OBR's
3. BAC Resolution
4. Stock Position (for Stocking Items)
5. Abstract of Quotations w/ Validation
6. Evaluation (if not the lowest bidder/tie bids)
7. Technical Specifications (if applicable)
8. Price Quotations w/ Validation
9. Document Request List (at least 3 supplier)
10. PHILGEPS Organization ID / PHILGEPS Certification (for Red Membership - Merchant Details from PHILGEPS)
11. PhilGeps posting of Invitation to bid
12. Website posting of Invitation to Bid
13. Mayor's/Business Permit (for expired permits an old permit and receipt for renewal can be attached)
14. Professional License / CV (Consulting)
15. PCAB License and Registration (Infra)
16. FDA-Certificate of Product Registration (for Drugs and Meds); Certificate of Medical Devices Registration (for Medical Supplies, Equipment and Instruments)
17. FDA-License to Operate (for Drugs and Meds, Medical Supplies, Equipments and Instruments)
18. Annual Income/Business Tax Return (for ABC's P500,000)
19. Omnibus Sworn Statement (for ABC's above P50,000)
20. Purchased Request (PR)
21. Certification as to Availability of Funds (CAF)
22. PhilGeps Posting of Award (for ABC's above P50,000)
23. Certification for Small Value Procurement
24. Notice to Proceed (Unsigned)
25. Notice of Award (Signed)

**Small Value, Rev. 2, effectivity June 22, 2023** (from PO 26-07-0498). Footer: *Updated 2016 Revised IRR of RA No. 9184 (as of 15 April 2023); *Manual of Procedures for the Procurement of Good and Services.
1. Purchase Order (PO)
2. BUR's/OBR's
3. BAC Resolution
4. Abstract of Quotations
5. Evaluation (if not the lowest bidder/tie bids)
6. Price Quotations w/ Validation
7. Document Request List (at least 3 supplier)
8. PHILGEPS Registration Number
9. Philgeps posting of Invitation to bid
10. Website posting of Invitation to Bid
11. Mayor's/Business Permit (in cases where permits are expired, old permit and receipt for renewal)
12. FDA-Certificate of Product Registration / Certificate of Medical Devices Registration (if applicable)
13. FDA-License to Operate (if applicable)
14. Annual Income Tax Return (Above 500,000 php)
15. Omnibus Sworn Statements (Above 50,000 php)
16. Purchased Request (PR)
17. Certification as to Availability of Funds (CAF)
18. PhilGEPS Posting of Award
19. Notice to Proceed (Unsigned)
20. Notice of Award (Signed)

**Right half, "Payment" (Accounting / DV Team)** is the list the payment review already uses (step 7.1b). Its lower part repeats the Procurement papers in their final form. From the Competitive scan the repeated lines are: Approved Purchased Order Conformed by Supplier; BUR's/OBR's; PhilGEPS Posting of Award, PO and NTP; Website Posting of Award, PO and NTP; Notice to Proceed (Signed); Notice of Award (Signed); Stock Position (for stocking); Delivery Schedule (if applicable); COA Transmittal; the two FDA lines; PhilGEPS Certificate of Registration (Platinum); Mayor's/Business Permit; Omnibus Sworn Statements (OSS); BAC Resolutions; Abstract of Bids; Sealed Bids; Purchased Request (PR); Certification as to Availability of Funds (CAF); Philgeps posting of Invitation to bid; Website posting of Invitation to Bid. The Small Value scans repeat their own left lists the same way (plus Certification on the date for computation of liquidating damages).

Assumed `maps_to` for step 4.8c (PROVISIONAL, matching label to label; the step proposes the real keys): Purchase Order (PO) to Approved Purchased Order Conformed by Supplier; PhilGEPS Posting of Award to PhilGEPS Posting of Award, PO and NTP; Notice of Award (Signed) to Notice of Award (Signed); every other line to the payment line with the same label. NO match: "Notice to Proceed (Unsigned)" (the payment line is "Signed"), "Certification for Small Value Procurement", and any line the payment list does not repeat. The payment-only lines (Disbursement Voucher, Inspection and Acceptance Report, Inventory Custodian Slip, warranty, calibration and training certificates, Charge Invoice / SOA / Delivery Receipt, Guarantee Letter, Property Acknowledgement Receipt, VAT-exempt certificate, extension and cancellation letters, lists of participants and recipients) belong to the DV Team only.
