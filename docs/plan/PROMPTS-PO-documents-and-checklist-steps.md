# PROMPTS 4.8a to 4.8d: send back to Procurement, PO checklist, page marking, extra uploads

Written 2026-12-17 after the MMS Head's suggestions. 4.8a and 4.8b are DONE (2026-12-17); 4.8c and 4.8d are not built. Use ONE new chat per step, in this order: 4.8a, 4.8b, 4.8c, 4.8d. Steps 4.8c and 4.8d are one design (the "contents" of a PO's documents) but are built in two sessions. The next free decision number is 77 (check CONTEXT.md first: the last used was 76, step 4.8b).

All four steps share these rules (they are repeated inside each prompt):
- The MMS Head's questions are still unanswered (file `MMS-Questions-PO-Workflow-Changes.docx`). Everything below is PROVISIONAL: keep each choice in config or one small place, tell the user which defaults you chose, and add them to "Assumptions to confirm" in CONTEXT.md.
- Nothing new may BLOCK a user. Warn, never stop (except what already blocks today).
- User friendliness is the main goal: few clicks, sensible defaults, plain words, no codes in the screens.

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

## Step 4.8c: Mark what is inside a scanned PDF (the "PO Bundle" contents)

### Attach
- `app/Enums/PoDocumentType.php`, `app/Models/PoDocument.php`, `app/Support/PoDocumentOrder.php`
- `app/Services/PoDocumentService.php`, `app/Services/PoPdfService.php` (or whichever builds the combined PDF: find with `findstr /s /i /m "Qpdf" app\*.php`, attach every file it lists, including `app/Support/Qpdf.php`)
- `app/Http/Controllers/PoDocumentController.php`, the PO document Policy, `routes/web.php`
- the migration `2026_11_17_100000_create_po_documents_table.php` and the newest migration
- `config/mms.php` (the `documents` and `pdf` blocks), `docs/PDF-MERGE.md`
- `resources/js/components/purchase-orders/po-document-upload-form.tsx`, `po-documents-panel.tsx`, and the viewer component (go-to-page buttons, decision 39)
- tests: `findstr /s /i /m "PoDocument" tests\*.php`, attach every file it lists
- a real test PDF with about 8 pages (scan or Word PDF)

### Prompt
```
Step 4.8c of the MMS project: mark the contents of a scanned PDF. Read CONTEXT.md decisions 28 to 31 and 37 to 41 first (documents, combined PDF, viewer, go-to-page).

Procurement often scans many papers into ONE PDF uploaded as "PO Bundle". Automatic recognition is NOT wanted (poor scans, privacy). Instead, after an upload the user MARKS which pages are which paper, for example "Pages 1 to 4: Purchase Order". The marking is only information about the file; the PDF itself is never changed.

Evaluate first (no code) and wait for my approval, then build. My recommendation:
- A new table (for example `po_document_sections`: po_document_id, type_key, from_page, to_page, sort). A section belongs to ONE file; ranges inside one file may not overlap and must lie inside the page count (read it with `Qpdf::pageCount()` at upload; store it if not stored). Voiding or replacing a file removes its sections (say so in a message). Page numbers always refer to THAT file; page numbers in the combined PDF are DERIVED (offset), never stored.
- After upload of a PO Bundle (or any multi-page file), show an OPTIONAL panel "What is inside this file?": the page count, rows of [paper type dropdown] [from page] [to page], "+ Add another", a Preview button per row that opens the viewer at that page, and Save. Typed page ranges first; page thumbnails with tick boxes are NOT in this step.
- A button "Use the same layout as the last PO" that fills the rows from the most recent PO's bundle when the page counts match.
- The paper types for marking: a separate small config list `documents.bundle_contents` (key, label, sort), because the real list is unknown yet (MMS question): start with a SAMPLE list and flag it as a sample like `checklist_is_sample`.
- The PO page shows a CONTENTS list ("Purchase Order: pages 1 to 4") with a "Go to" button on each line (reuse the existing go-to-page code, which works on the combined PDF) and a filter in the PO documents panel by paper type. Optional later (do NOT build): link a section to a checklist item of step 4.8b.
- Marking is optional, never blocks Submit or anything else; add one line to the Reviewer's view ("contents not marked") only if it fits the existing next-step text.
- Permission: the same one that uploads PO documents; no new permission unless unavoidable. Audit every save.
- Keep the combined PDF build UNCHANGED in this step (4.8d changes it).

Rules: provisional choices in config; add to "Assumptions to confirm"; tests prefix `bundle_` in a new test file (page range rules, overlap, outside the page count, voided file removes sections, same-layout button, permission); php -l on every file; run `npm run build` mentally for Wayfinder route names (see the route-name rule in CONTEXT.md).

Give complete files in the project folder structure in ONE zip, exact PowerShell commands, how to test, and PROGRESS.md and CONTEXT.md paste blocks.
```

---

## Step 4.8d: Extra uploads join their paper group; reorder; combined PDF follows the contents

### Attach
Everything from step 4.8c, plus the files that step 4.8c produced (its zip), and:
- `app/Support/PoDocumentOrder.php`, the code that builds the combined PDF (`Qpdf::merge()` caller)
- the reorder code (permission `documents.reorder`, decision 38 and 39) and its tests

### Prompt
```
Step 4.8d of the MMS project: extra uploads and the order of pages. Read CONTEXT.md decisions 28 to 31, 37 to 41 and the decision of step 4.8c first.

Example: pages 1 to 3 of the Purchase Order were marked inside the PO Bundle; page 4 was forgotten and is uploaded later as a new file with type "Purchase Order". The new page must be placed AFTER pages 1 to 3 of the same paper, automatically. The user can still move it earlier.

Evaluate first (no code) and wait for my approval, then build. My recommendation:
- ITEM = a whole file of one paper type, OR one marked section (page range) of a bundle file. The combined PDF is built from items grouped by PAPER TYPE in the type's sort order (`documents.types`), and inside a type by an explicit position. A new upload of a type, or a new section, gets the NEXT position inside that type automatically. qpdf builds the slices (`--pages file 1-3 file2 1-z`): reuse `Qpdf` and test with a real 8-page file; keep the build atomic as today.
- Files without sections behave EXACTLY as today (same order as now, so old POs do not change). Unmarked bundle files stay as one item.
- Move up / move down on each item of a paper type (not drag and drop), with the same permission rules as today's reorder plus: Procurement before Submit, the Reviewer after (say which permissions). Show the CONTENTS list from 4.8c as the place where the order is managed ("Purchase Order: 1. Bundle pages 1 to 3, 2. Extra upload page 4") with a clear "will appear in the combined PDF in this order" note.
- Rebuild the combined PDF after every change, as today. Say what happens to "Go to page" buttons (derived from the new order).
- Adding extra papers after Verified: keep TODAY's rules; do not widen them.
- Voiding an item removes it from the order and the PDF; positions close up.

Rules: provisional choices in config; add to "Assumptions to confirm"; tests prefix `grp_` in a new test file: automatic next position, a section plus an upload in one type, move up and down, old POs unchanged (use the existing tests as the regression), void closes the gap, the combined PDF page count equals the sum of the items; php -l on every file.

Give complete files in the project folder structure in ONE zip, exact PowerShell commands, how to test, and PROGRESS.md and CONTEXT.md paste blocks.
```

---

## After all four steps
- Update `docs/PDF-MERGE.md` and the user manual text if one exists.
- Update the interview file with the answers the MMS office gave.