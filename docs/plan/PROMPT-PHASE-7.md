# Phase 7 (Part 4: DV and Finance), updated for the current progress (2026-11-29)

Replaces the old 7.1 to 7.3 text of DEVELOPMENT-GUIDE.docx. Phases 0 to 6 are DONE (decisions 1 to 61; the next decision number is 62). Do NOT use the guide's Phase 0 to 6 prompts again.

## Every Phase 7 session
Attach: CONTEXT.md, PROGRESS.md (the latest ones), MMS_PO_to_DV_Workflow.pdf (the final flowchart, Part 4: it wins over the briefing).
Paste: the Standard Preamble (guide) PLUS the line "Decisions go up to 61, number new ones from 62. Say which existing tests could break and which were or were not run. Show migrations, permissions, routes and rules and WAIT for my OK before coding. Keep every unconfirmed step provisional in config/mms.php, marked in the docs."
Then paste ONE of the prompts below, in order. Do not skip 7.0.

## 7.0 Plan first (one short chat, no code)
Attach: the above + PHASE-6-PLAN.md (as the model for the plan) + briefing PDF pages 10, 11 and 19 + the BLANK DV and IAR Transmittal forms (scans, Excel or PDF).
Prompt:
> Phase 7 (Part 4). Do NOT code. Write PHASE-7-PLAN.md in the style of PHASE-6-PLAN.md: where we are; steps 7.1, 7.2, 7.3 in order with dependencies, files to attach, the questions I must ask MMS, PROVISIONAL defaults so I can build without waiting (kept in config, marked everywhere), the statuses and permissions needed (check what `config/mms_access.php`, the `DvStatus` enum and the `dv-finance` section already have before proposing new ones), and a paste-ready prompt for each step. Also propose defaults for: DV per PO or per delivery; DV and Transmittal numbering; whether pending property documents (PAR / Sub-PAR / ICS) block payment; the override scope; what happens to a PO whose delivery is not complete. Ask me only the questions that block the plan.

## 7.1 Checklist review and MMS Head override
Attach: CONTEXT.md, PROGRESS.md, PHASE-7-PLAN.md, flowchart Part 4, and these code files: app/Support/PoDocumentChecklist.php, app/Support/DeliveryDocumentRule.php, app/Services/DeliveryDocumentService.php (the 5.3 completeness gate is the pattern to copy), app/Enums/DvStatus.php, config/mms_access.php, config/mms.php, routes/web.php, app/Models/PurchaseOrder.php, app/Models/Delivery.php.
Prompt:
> Step 7.1, as planned in PHASE-7-PLAN.md. The DV Processor reviews the supplier document checklist (configurable list in config, each item present or missing) and the "Documents incomplete?" gate. If incomplete, processing is blocked unless the MMS Head overrides (permission `dv.override-incomplete`, required reason, audit-logged). Keep the override scope narrow and easy to change. Follow the 5.3 gate pattern (Rule class, Service, Policy, Audit). Show migrations, permissions, routes and rules first and wait for my OK.
Done when: an incomplete PO is blocked for the DV Processor and passes after the MMS Head's logged override.

## 7.2 Generate DV and IAR Transmittal
Attach: CONTEXT.md, PROGRESS.md, PHASE-7-PLAN.md, the BLANK DV and IAR Transmittal forms, flowchart Part 4, briefing pages 10 and 11, the 7.1 files, the whole app/Support/Print/ folder (zip) plus app/Services/PropertyPrintService.php, app/Http/Controllers/PropertyPrintController.php, app/Support/PropertyPrintRule.php and tests/Feature/PropertyPrintTest.php (the print pattern from 6.3, decision 60), public/images/zcmc.png and DOH-small.png.
Prompt:
> Step 7.2, as planned. Auto-generate the DV (editable BEFORE printing) and the IAR Transmittal from system data as print-ready A4 pages matching the attached forms, with the 4.6 / 6.3 print stack (dompdf through Renderer, absolute placement, generated on every call and not stored, decision 40; audit event on print). Create `dvs`; a DV can link to one or more deliveries (support both per PO and per delivery). Use the numbering agreed in PHASE-7-PLAN.md (a guess in config, provisional). Ask before inventing anything not in the forms.
Done when: a DV and transmittal can be generated, edited, and printed for a PO.

## 7.3 Finance processing flow
Attach: CONTEXT.md, PROGRESS.md, PHASE-7-PLAN.md, flowchart Part 4, briefing pages 10, 11 and 19, the 7.1 and 7.2 files (models, service, controller, show page), app/Services/PurchaseOrderService.php (for `syncClosed()`), app/Support/StatusTransition.php, app/Enums/DvStatus.php.
Prompt:
> Step 7.3, as planned. After printing, the DV becomes "For Finance Processing" and an event fires (no email). MMS Staff (Messenger) records forwarding to Finance (who, when) with an upload slot for the signature and photo documentation (subject to DPU clearance: do not enforce). Finance confirms receipt with a button (real eSignature not decided). The Cashier marks Payment Disbursed (then call `PurchaseOrderService::syncClosed()`, which closes the PO) or returns it with a required reason, back to the DV Processor, shown in "Pending Finance returns"; support resubmission (returned -> draft). Use `StatusTransition::apply()`. Mark every unconfirmed step with a TODO and keep it in the open questions.
Done when: a PO can go from DV to payment disbursed, and a returned DV can be fixed and resubmitted.

## If a chat runs out
Send: "Stop coding. Update PROGRESS.md with exactly what is done and what is left in this step, and list the exact files I should attach to the next chat."
