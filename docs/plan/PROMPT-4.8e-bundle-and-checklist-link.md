# PROMPT 4.8e (REVISED 2026-12-22): link "Mark what is inside" and single-paper uploads to the checklist

**STATUS 2026-12-23: Batch 1 (PART 1 and PART 2) is DONE and tested (CONTEXT decision 79). Do not build them again. Batch 2 (PART 3 and PART 4) is DONE and tested 2026-12-23 (decision 80). PART 5 is DONE and tested 2026-12-23 (decision 81). Step 4.8e is complete.** Where Batch 1 differs from the text below, decision 79 wins: Emergency Cases use a new `emergency_r4` form (Emergency Rev 4), not `small_value_r3`; the upload type `guarantee_letter` is `retired`; its old files are counted as a single paper (done in PART 4).

Written 2026-12-22 after the MMS Head saw the system (his comments are in section 1). 4.8a to 4.8d are DONE (CONTEXT decisions 75 to 78; the next free decision number is **79**, check CONTEXT.md first). Use ONE new chat for this step.

This REPLACES the old 4.8e of `PROMPTS-PO-documents-and-checklist-steps.md`. The old 4.8e had three parts; they are now split like this:
- **4.8e (this file):** Rev 3 only, Guarantee Letter, auto-OK from page marks, red "not identified yet" indicator, two upload ways feeding ONE checklist, Submit to MMS gated on the required papers.
- **4.8i (later, small):** the Send Back to Procurement changes (section 2 below).
- **4.8j (later):** the rest of the old 4.8e: order of pages in the combined PDF ("paper groups", move up/down per item) and late papers after Verified.
4.8f (payment review reads the Procurement checklist), 4.8g and 4.8h are unchanged.

## 1. What the MMS Head said (2026-12-22), kept word for word in meaning

He wants to cut the workload of MMS staff, especially the Reviewer.

A. **Checklist and uploading must be connected.** Procurement uploads ONE PDF with the whole PO bundle, uses "Mark what's inside" and gives each document its page range (Purchase Order on pages 1-4: pick Purchase Order, type 1-4). Once the type and pages are identified, the checklist item (Purchase Order) is marked **OK automatically**.
B. **Required documents indicator.** A required document with no pages assigned shows a red indicator (or similar) so Procurement knows action is needed; Procurement completes it by picking the document and its pages.
C. **Restrict Submission.** "Submit to MMS" stays disabled while any required document is not uploaded or identified through the checklist. Documents marked **N/A are exempt**.
D. **Guarantee Letter.** It is a REQUIRED document. It currently has its own dropdown selection; decide whether it belongs in "Mark what's inside" (recommended: yes) and make sure it is in the checklist and in the submission check.
E. **Two ways to upload:** (1) as a bundle, one PDF with several papers, then "Mark what's inside"; (2) separately, one file per paper, picking the paper from the checklist. If separate, the papers of the checklist must be in the document type dropdown. BOTH ways must update the SAME checklist, with no duplicate or unnecessary manual work.
F. **Checklist version:** use ONLY Revision 3 and drop Revision 2 entirely.

Outside this step: section 2 (Send Back) is step 4.8i; the 25 checklist modes (Procurement will send the list), the OSS rule by threshold (link requested from Ma'am Ciara), the Inspector dropdown (list from Ma'am Yara) and the official supplier list are NOT built here because the data is not here yet. Do not invent them.

## 2. Attach

Always: `CONTEXT.md`, `PROGRESS.md` (both updated 2026-12-21), `PHASE-9-PLAN.md`, `MMS_PO_to_DV_Workflow_FINAL.pdf`, `PROMPTS-PO-documents-and-checklist-steps.md` and this file, the project zip, and one real PO bundle PDF of about 20 pages.

Files to read first (all are in the zip): `config/mms.php` (`procurement_checklists`, `documents`, `review`, the document types), `app/Support/PoChecklistForm.php`, `app/Services/PoChecklistService.php`, `app/Services/PoDocumentSectionService.php`, `app/Support/PageRanges.php`, `app/Models/PoDocumentSection.php`, `app/Models/PoChecklistItem.php`, `app/Enums/PoDocumentType.php`, `app/Support/PoDocumentChecklist.php`, `app/Services/PoDocumentService.php`, `app/Http/Controllers/PoDocumentController.php`, `app/Services/PurchaseOrderService.php` (Submit to Reviewer), `app/Http/Controllers/PurchaseOrderController.php`, `app/Support/NextStepRule.php`; `resources/js/components/purchase-orders/` (`po-document-upload-form.tsx`, `po-documents-panel.tsx`, `po-file-contents.tsx`, `po-checklist-panel.tsx`, `po-submit-button.tsx`, `po-page-ranges.ts`); tests `PoChecklistFormTest`, `PoChecklistTest`, `PoBundleTest`, `PoDocumentTypesTest`, `PoDocumentTest`, `NextStepTest`, `PaymentReviewTest`.

## 3. Prompt

```
Step 4.8e of the MMS project (REVISED): link "Mark what is inside" and single-paper uploads to the checklist. Read the prompts file section "What changed on 2026-12-18", this file's section 1 (the MMS Head's comments of 2026-12-22) and CONTEXT.md decisions 28 to 31, 37 to 41, 75 to 78 first.

This is a PROVISIONAL step: keep every choice in config or one small place, tell me which defaults you chose and add them to "Assumptions to confirm" in CONTEXT.md. User friendliness is the main goal: few clicks, plain words, no codes on screen. Use the existing permissions (Procurement: po.upload-files; Reviewer: po.review, through PoChecklistService::side()); NO new permission unless unavoidable (then ask me first).

EXCEPTION to the rule "nothing new may block a user": the MMS Head now WANTS Submit to MMS to be blocked while a required paper is not identified (part 5). Keep it behind a config switch (below), and block nothing else new.

Evaluate first (no code) and wait for my approval, then build. My recommendation:

PART 1. Rev 3 only, and the Guarantee Letter (small, do it first)
- Remove the form `small_value_r2` (and Rev 2 logic) from `mms.procurement_checklists` and `PoChecklistForm`. Competitive has Rev 3 only; Small Value and Emergency Cases use `small_value_r3`; the dropdown "Use another form" offers only Rev 3 forms. A PO that already has `procurement_form = small_value_r2` must keep working (fall back to `small_value_r3`; marks of papers the Rev 3 form does not list stay hidden, never deleted, as in decision 77). No data is deleted. Update PoChecklistFormTest and the decision 77 caveat about PO 26-07-0498.
- Add the Guarantee Letter as a paper kind (key `guarantee_letter`) to both Rev 3 lists, REQUIRED (the MMS Head says it is required). Find the payment checklist line for the guarantee letter and map it with `maps_to`. Find the existing "Guarantee Letter" upload type (enum, config, labels, tests): say what happens to files already stored with it (recommended: they stay valid and count as a single-paper file of the paper `guarantee_letter`) and remove the separate dropdown entry for NEW uploads so there is ONE source of truth. Search the whole project for the old type.

PART 2. Page marks mark the checklist OK automatically (reverses the rule of decision 78 that saving page marks never changes a mark; update decision 78 and the PoBundleTest test "never changes a checklist mark")
- Saving page marks for a paper sets Procurement's mark of that paper to OK, ONLY where the paper has no mark yet. It NEVER overrides a manual Missing (soon "With Comments"), N/A or note. Clearing a paper's pages (or voiding, replacing or removing its file) takes back an OK that came from the pages, but NEVER a manual OK. For that, store where an OK came from (one small nullable column, for example `po_checklist_items.state_source` = 'pages', or a better idea; justify; one migration at most). The Reviewer can still correct a mark and the latest change still counts (decision 76). Go through `PoChecklistService` so the side, the reason after Verified and the audit are the same as any checklist save; write ONE audit entry for the save.
- The 4.8d button "Mark the papers found in the bundle as OK" becomes mostly redundant. Say whether to keep it (for pages marked before this step) or remove it; recommend one.

PART 3. The red indicator ("not identified yet")
- A paper is IDENTIFIED when it has pages marked in a file, or a single-paper file, or its final mark is N/A (exempt). A required paper that is not identified shows a red indicator on its checklist row, a red count on the checklist title ("3 required papers not identified yet") and the same count with the names on the Documents tab next to the "Mark what is inside" card. Decide how a manual OK with no file behaves (recommend: NOT identified, because the MMS Head wants the paper uploaded or identified) and how a paper marked Missing (shown as "With Comments" from step 4.8i; the stored value stays `missing`) behaves (recommend: not identified); list these two as questions for the MMS Head. Do NOT rename or remove the Missing button in this step: that is 4.8i.
- Procurement fixes it from the same place: the row has an "Identify" action that opens the right file's editor (or the upload form with that paper preselected). Keep it to one or two clicks.
- NextStepRule: Procurement's step mentions the number of papers still to identify (reuse the 4.8b facts `checklist_left` style); the Reviewer's step does not change. Pass the fact from the controller that already builds the PO page; no new permission, no new step.

PART 4. Two ways to upload, ONE checklist
- The upload form asks first: "One PDF with several papers (then mark what is inside)" or "One paper per file (pick which paper)". For "One paper per file" the form shows a dropdown of THIS PO's checklist papers (they come from the form chosen for the PO, so the Guarantee Letter and every other paper are in it) plus "Other". Evaluate this against the existing type dropdown and tell me the friendliest version. Recommended design: a single-paper file is a file of a small number of FILE types (PO Bundle, Procurement Checklist scan, Single paper, Other) with ONE `po_document_sections` row spanning all its pages and the paper kind; so the Contents list, Go to page, Preview and the checklist link all work the same for both ways. Images turned into a 1-page PDF are 1-page files: relax the "2 or more pages" rule of 4.8d for single-paper files only.
- Both ways call the SAME service function that updates the checklist (part 2), so there is no second code path. One paper may have several files or sections (they simply join the same paper); the ORDER of pages is NOT changed here (upload order, as today; paper groups are step 4.8j).
- The old "required types" count (x of y types) is replaced by the papers count of the checklist if that is cleaner (one source of truth); say what you recommend and what happens to its tests (PoDocumentTypesTest).
- A single-paper file shows "Paper: <name>" with a "Change paper" dropdown (same who and when as the editor; reason after Verified). Void, replace and remove remove its paper mark and take back an OK that came from it.

PART 5. Submit to MMS (the gate)
- The Submit button (today "Submit to Reviewer"; ask me whether the label becomes "Submit to MMS") is disabled while any REQUIRED paper is not identified; N/A papers are exempt. The button says why in plain words and lists the papers by name. The SERVER refuses too (service level, not only the button), with the same list, and the same rule applies when a returned PO is submitted again.
- Behind a config switch `mms.review.require_papers_to_submit` (env `MMS_REQUIRE_PAPERS_TO_SUBMIT`), default FALSE until MMS confirms which papers are required (the required list of decision 77 is still a guess). The red indicator of part 3 shows whatever the switch says. Tell me clearly in your reply how to turn the gate on.
- Which papers are required stays in the `required` flags of `mms.procurement_checklists` (one place). OSS by threshold is NOT built (the threshold is not known yet): leave a clear place for a `required_when` rule and say so.

Tests: new file `PoPaperLinkTest`, prefix `pidnt_`: Rev 2 gone and an old Rev 2 PO still opens; Guarantee Letter in both lists and required; saving pages marks OK only where no mark exists; a manual Missing or N/A is never overridden; clearing pages takes back an auto OK but never a manual OK; the Reviewer's correction wins; one audit entry per save; the red list and count; N/A exempt; single-paper upload creates one section and the checklist follows; both ways give the same checklist state; void and replace take back the auto OK; the gate with the switch off (nothing blocks) and on (the button and the server refuse, N/A exempt, resubmit after a return); old files still work. Update the tests that the change breaks (PoBundleTest, PoChecklistFormTest, PoDocumentTypesTest) and say exactly which. Run php -l on every file, and tell me to run `npx tsc --noEmit` (this project has no npm "types" or "lint" scripts).

How to hand over the work: NO zip. Give every NEW file as its full content and every CHANGED file as its full content when it is under about 250 lines, otherwise as exact find-and-replace blocks (old text and new text) that I can paste. Then the exact PowerShell commands (`php artisan migrate`, `php artisan test --filter=...`, the whole run, `npx tsc --noEmit`), how to test by hand, and the PROGRESS.md and CONTEXT.md changes as paste blocks (decision 79, and the update of decisions 77 and 78). Say which choices are PROVISIONAL.
```

## 4. Questions to ask the MMS Head and the DV Team (add the answers to "Assumptions to confirm")

1. Which papers are REQUIRED on each Rev 3 form? (The list is a guess; the gate needs the real one.) Is the Guarantee Letter always required or only "if applicable"?
2. Does a paper ticked OK by hand, with no file and no pages, count as identified? (Assumed: no.) Does "With Comments" count? (Assumed: no, it is a paper with a problem; it stays blocked until it has a file or pages.) Is a paper that is absent something staff should tick (a "Missing" button), or is the automatic red "not identified yet" warning enough? (Assumed: the warning is enough, so the PO checklist has OK / With Comments / N/A and no Missing button.)
3. Should the button say "Submit to MMS" instead of "Submit to Reviewer"?
4. Can a PO be submitted before the gate is switched on? (The switch starts OFF so nothing blocks until MMS agrees.)
5. The 25 checklist modes: send the list (Procurement). Does each mode have its own checklist, and does it replace the three forms?
6. OSS: the threshold and where it applies (link requested from Ma'am Ciara).
7. Inspector dropdown: the official list (Ma'am Yara). Supplier dropdown: the official supplier list.

## 5. Step 4.8i (later, small): Send Back to Procurement changes

Not part of 4.8e. Assumed for now (the MMS Head is not sure, see question 2 above): the PO checklist (Procurement and Reviewer marks) shows THREE buttons, **OK / With Comments / N/A**. "Missing" is no longer a button: a paper that is absent is shown by the automatic red "not identified yet" indicator of 4.8e. Rules:
- The stored value stays `missing` (old rows, tests and audit text keep working); only the LABEL changes, read from config (for example `mms.checklist_labels`) so the MMS Head can switch back with one line. Old rows marked Missing show as "With Comments".
- "With Comments" asks for a note (the label means "see comments"). It is NOT identified for the Submit gate of 4.8e: a required paper marked With Comments stays blocked until it has a file or pages.
- The PAYMENT review checklist (DV Team, decision 62, `payment_review_checklist`) is NOT changed: there "Missing" keeps its meaning and its check. When the payment review starts from the PO checklist (4.8f), a PO line marked With Comments starts as "Missing" there (the DV Team decides), and say so on screen.
- The Send Back modal lists the papers that are not identified or marked With Comments as a checklist the Reviewer ticks (and may add a note per paper), so Procurement sees exactly which papers to fix. This feeds the `needs` of step 4.8a-2 (decision 75), the banner and the next-step text. No new permission.
Prompt to be written when 4.8e is done.

## 6. Step 4.8j (later): order of pages and late papers

The rest of the old 4.8e (see `PROMPTS-PO-documents-and-checklist-steps.md`): "paper groups" order in the combined PDF, move up/down per item, and late papers after Verified (add only, with a reason). It builds on the sections of 4.8d and the single-paper files of this step.
