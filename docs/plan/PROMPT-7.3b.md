# PROMPT-7.3b: display part of step 7.3

Open a NEW chat. Attach the files below, then paste the prompt.

## Attach

**Docs (the updated versions from this hand-off)**
- CONTEXT.md, PROGRESS.md, PHASE-7-PLAN.md, PHASE-9-PLAN.md, STEP-7.3a-NOTES.md

**1. PO "Payments" tab and the PO progress bar**
- `app/Http/Controllers/PurchaseOrderController.php` (the `payment` prop and `journey()`)
- `resources/js/pages/purchase-orders/show.tsx`
- `resources/js/components/purchase-orders/po-payment-actions.tsx`, `po-flow.ts`
- `resources/js/components/dv-finance/flow-strip.tsx`, `finance-card.tsx`, `record-header.tsx`, `payment-shared.tsx` (wherever it is), `resources/js/components/page-tabs.tsx`
- `app/Models/DisbursementVoucher.php`, `app/Models/DvHandover.php`, `app/Enums/DvStatus.php`
- `app/Services/DisbursementVoucherService.php` (`detail()` already builds the handover and payment data), `app/Support/DvRule.php`, `app/Support/PoClosingRule.php`, `app/Support/DeliveryTotals.php`
- `app/Policies/DisbursementVoucherPolicy.php`
- Tests that read the PO detail props: `tests/Feature/PaymentReviewTest.php`, `tests/Feature/PurchaseOrderTest.php`

**2. Dashboard widgets**
- `config/dashboard.php`, `app/Services/DashboardService.php`, `app/Repositories/DashboardRepository.php`
- `resources/js/pages/dashboard.tsx`, `resources/js/components/dashboard/dashboard-types.ts`, `dashboard-widgets.tsx`
- `tests/Feature/DashboardTest.php`

**3. NextStepRule**
- `app/Support/NextStepRule.php`, `tests/Unit/NextStepRuleTest.php`, `tests/Feature/NextStepTest.php`

**Also**
- `config/mms.php`, `config/mms_access.php`
- The three files of the Finance menu fix (use the NEW versions): `DisbursementVoucherController.php`, `routes/web.php`, `tests/Feature/DvFinanceTest.php`
- `app/Http/Controllers/DvFinanceController.php`, `tests/Feature/DvFinanceTest.php`

Not needed: the print files, the payment review files, the migrations.

## Prompt

Step 7.3 is mostly done (I called it 7.3a): handover, Finance receipt, disbursement, return, reopen and the PO closing rule are built and tested. The menu fix (Finance and Messenger open the DV list) is also in.

Now do the remaining display part of 7.3, which I call 7.3b:

1. The PO page "Payments" tab: each DV with its status, handovers, payment data and the return reason, plus a paid / unpaid mark per delivery (derived, never stored). Also let the PO progress bar steps "IAR transmittal" and "Finance" (`po-flow.ts`) use the DV facts instead of staying grey.
2. The dashboard widgets "DV processing status" and "Pending Finance returns" (follow "Wiring a placeholder later" in PHASE-9-PLAN.md). For the placeholder "PO and DV summary", tell me in the plan what you would show and ask whether to build it or drop it.
3. The 7.3 steps in `NextStepRule` (Messenger handover, Finance confirms receipt, Cashier disburses, DV Processor reopens a returned DV), one case and one test each, with the facts passed from the controller that already builds the page. Keep the order of the work and add no permission.

Rules: no new permission, no new section, no migration unless you show me why first. The server decides, React draws. Show me the plan first (files to change, the exact facts and queries, which existing tests could change) and wait for my OK, then build.

When done, give me paste blocks for PROGRESS.md, CONTEXT.md (addition to decision 64), PHASE-7-PLAN.md and PHASE-9-PLAN.md covering 7.3b, and tell me which tests to run.
