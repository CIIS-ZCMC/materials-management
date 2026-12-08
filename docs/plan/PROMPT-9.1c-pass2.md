# Prompt and attachments: "Your next step", pass 2 (and later pass 3)

Where this belongs: Phase 9, step 9.1c (see PHASE-9-PLAN.md section 9.1c and CONTEXT.md decision 65). Pass 1 (PO page) is DONE and tested. Updated 2026-12-08 after 7.3b: the DV steps now exist in `NextStepRule` (send_dv, record_handover, confirm_receipt, mark_disbursed, reopen_dv) and the PO page already shows them.

## ATTACH (pass 2). Use the latest versions from your project.

Always:
- CONTEXT.md, PROGRESS.md, PHASE-9-PLAN.md, PHASE-7-PLAN.md  (the updated ones from this package)

What pass 1 built (so the session extends it and does not reinvent it):
- app/Support/NextStepRule.php (now 27 tests, includes the DV and Finance steps of 7.2b and 7.3b)
- tests/Unit/NextStepRuleTest.php, tests/Feature/NextStepTest.php
- app/Http/Controllers/PurchaseOrderController.php, app/Http/Controllers/DeliveryController.php
- resources/js/components/purchase-orders/next-step-banner.tsx
- resources/js/components/page-tabs.tsx
- resources/js/pages/purchase-orders/show.tsx
- resources/js/components/dv-finance/flow-strip.tsx and resources/js/components/purchase-orders/po-flow.ts

Deliveries page:
- resources/js/pages/deliveries/show.tsx
- app/Support/DeliveryDocumentRule.php, app/Support/DeliveryItemRule.php
- app/Services/DeliveryItemService.php

Property documents pages:
- resources/js/pages/property-documents/index.tsx and resources/js/pages/property-documents/show.tsx
- app/Http/Controllers/PropertyDocumentController.php
- app/Services/PropertyOverviewService.php and its repository (interface and class)
- app/Policies/ for the property permissions (PropertyDecisionPolicy or the file that holds decide, issue, void)
- app/Support/PropertyDocumentRule.php

DV & Finance pages (updated: 7.2b and 7.3 are built, so the DV page and the DV list are in scope):
- resources/js/pages/dv-finance/index.tsx (the review queue; only the DV Processor and MMS Head reach it, Messenger and Finance are redirected to the DV list)
- resources/js/pages/dv-finance/vouchers/show.tsx and vouchers/index.tsx, resources/js/components/dv-finance/finance-card.tsx, dv-nav.tsx
- app/Http/Controllers/PaymentReviewController.php, app/Services/PaymentReviewService.php
- app/Http/Controllers/DisbursementVoucherController.php, app/Services/DisbursementVoucherService.php (detail(), financeBlock()), app/Support/DvRule.php

Tip: if attachments are limited, send the "always" files, the pass 1 files and ONLY the group of the page you want first (Deliveries page is the smallest).

## PROMPT (paste this)

```
Step 9.1c pass 2 of the MMS project: extend the "Your next step" guide to the other pages. Read CONTEXT.md decision 65 and PHASE-9-PLAN.md
section 9.1c first. Pass 1 is built and its tests pass (NextStepRuleTest 27, NextStepTest 5, DvFinanceTest 33); the PO page shows a banner and a tab dot.

GOAL: a person who works through the process (Procurement, PO Reviewer, Encoder, Inventory Team, DV Processor) should see, on every page of
the process, what to do next, in the right order of the work: delivery recorded, documents complete (Mark complete), delivered quantities
updated (PO Reviewer, delivery.update-items), property documents (Inventory Team), payment review, DV (generate, print, send), handover (Messenger), receipt and payment (Finance and Cashier), reopen a returned DV (DV Processor). Never show a step out of that order.

DO, in this order (stop and tell me if a file I attached is missing):
1. Deliveries page (deliveries/show.tsx): show the banner. DeliveryController already sends `next_step` (NextStepRule::forDelivery). Give me the
   finished file. Add the step for the Inventory Team / next person after the delivered quantities are entered if it helps ("quantities updated,
   property documents are next" as a grey note), without inventing a permission.
2. Property documents line page (show.tsx) and list page (index.tsx): add NextStepRule::forPropertyLine(facts) and a small list-level note.
   Line steps: decide whether it is equipment (equipment.decide); issue the PAR then the Sub-PAR, or the ICS (par.generate / ics.generate);
   remarks needed for the "below" band; print the forms; then "Done: open the next pending line" with a link to the next pending line of the
   same PO. List page: a banner "N lines are waiting for you" for people who can act. Facts must come from data the controller already builds
   (PropertyOverviewService); no new query per row.
3. DV & Finance pages. (a) Queue (dv-finance/index.tsx): a banner for the DV Processor ("N POs are ready for a payment review", "N open reviews wait
   for you"). (b) DV page (vouchers/show.tsx) and DV list (vouchers/index.tsx): REUSE the existing DV steps of NextStepRule (finish_dv, send_dv,
   record_handover, confirm_receipt, mark_disbursed, reopen_dv); do not write them again. The DV page banner uses the facts of the DV it shows
   (status, printed, handovers of the current trip, received, return reason; see PurchaseOrderController::journey() and nextStep() for how the
   PO page builds them, and DisbursementVoucherService::detail() for the DV page). The DV list: a banner "N DVs wait for you" for the Messenger
   (for Finance processing, no handover yet), Finance (to receive, to pay) and the DV Processor (returned, to reopen), from counts the list
   controller already has or one grouped query, never a query per row. Mind that the finance card already has its own buttons: the banner only
   points at them. Do not duplicate the dashboard widgets "Pending DVs", "DV processing status" and "Pending Finance returns".
4. Tests: a case per new step in NextStepRuleTest (pure, no database) and one feature test per page that checks the prop for one role. Re-run
   DvFinanceTest, PaymentReviewTest, DashboardTest and NextStepTest, and say which existing tests could change BEFORE building.
5. Keep the rules of the project: server decides and React draws; ONE step per person per page; no new permission, no migration, no route;
   Policies and Rules stay the real protection; use existing components (next-step-banner, FlowStrip, PageTabs); responsive; no new library.
6. Do NOT rewrite PROGRESS.md or CONTEXT.md. Give me paste blocks (a PROGRESS summary line for 9.1c pass 2, a "Step 9.1c pass 2 checks"
   list, and a short addition to CONTEXT.md decision 65) and the by-hand edits, if any.

Write the code, run php -l on every PHP file you touch if you can, and list exactly which files to copy and which to edit by hand.
```

## PASS 3 (later, separate session): Dashboard card and PO list filter
Extra attachments (updated after 7.3b: the dashboard now also has dv_status, finance_returns and payment_pipeline): DashboardService.php, DashboardRepository.php, DashboardController.php, resources/js/pages/dashboard.tsx,
components/dashboard/dashboard-widgets.tsx, widget-card.tsx, dashboard-types.ts, config/dashboard.php, tests/Feature/DashboardTest.php (15 tests),
NextStepRule.php, PurchaseOrderController.php, config/mms_access.php, PurchaseOrderRepository.php, resources/js/pages/purchase-orders/index.tsx.

```
Step 9.1c pass 3: the Dashboard card "Waiting for you" and a PO list filter "waiting for me". Read CONTEXT.md decisions 63 and 65. The card must
count, per kind of step, how many POs or deliveries wait for THIS user (for example: POs to submit, POs to review, deliveries to complete,
deliveries to update, property lines to decide, payment reviews to start, and since 7.3b: DVs to send, to hand over (Messenger), to receive and to pay (Finance), returned DVs to reopen), each count linking to the right page. Use SQL counts (no N+1, no
loop over every PO); the rules stay the same as NextStepRule, so write the counting beside it and add a test that the counts and the PO page
banner agree for one seeded PO per step. The existing DV widgets (Pending DVs, DV processing status, Pending Finance returns, PO and DV summary) stay; the new card must not repeat their numbers, only link to the same pages. Gate it like the 9.1 widgets: DashboardService returns null for a person with nothing to do.
No new permission, no migration. Give paste blocks for PROGRESS.md and CONTEXT.md; do not rewrite them.
```
