# Step 7.3a: handover, Finance receipt, disbursement, return, reopen, PO closing

Written 2026-12-06 WITHOUT PHP (nothing run). Files are full copies on top of the 7.2b state; if you changed any of them, merge by hand.

## Run
1. Copy the folders over the project (18 files). 2. `php artisan migrate` (one file: table `dv_handovers` + 13 columns on `disbursement_vouchers`).
3. `php artisan test --filter=DvFinanceTest`, then `--filter=DisbursementVoucherTest` (one test changed), then the full suite.
4. `npm run build`. 5. Optional `.env`: `MMS_DV_HANDOVER_PHOTO=true` once the DPU clears photos (default false).

## What it does (no new permission)
- Messenger (`dv.forward`): record a handover (date/time, who received it at Finance, remarks, optional signed scan; photo only if the switch is on). No status change.
- Finance (`finance.receive`): Confirm receipt. Cashier/Finance (`finance.mark-disbursed`): Mark payment disbursed (required: `dv.finance.required` = check/ADA no., date, bank and account; OR no./date and JEV no. optional).
- Finance (`finance.return`): Return with remarks (5 to 500). DV Processor (`dv.prepare`): "Reopen as draft", print again, send again (transmittal shows RETURN).
- `PoClosingRule::sync()` (also `PurchaseOrderService::syncClosed()`): sets and clears `closed_at`, called after a DV is disbursed, returned or voided, and after a delivery is voided or reopened (TODO in `DeliveryService::void()` removed). The cancel/terminate call is for 8.1.
- Messenger and Finance may now OPEN a DV and the transmittal list (read only). That changed one old test (`DisbursementVoucherTest`, "keeps the DV screens ...": now only encoder and Procurement get 403).

## Update 2026-12-07 (after the browser check)
Tests and browser check reported by the user. Problem found: Finance saw an empty "DV & Finance" page ("Nothing to do here yet. The handover and Finance screens come in a later step."), the 7.1 landing note, and had no way to reach a DV from the menu. Fix (3 files, copy over the project): `app/Http/Controllers/DisbursementVoucherController.php` (new `landing()`), `routes/web.php` (`dv-finance.index` now points to `landing`), `tests/Feature/DvFinanceTest.php` (one new test: Finance and Messenger are redirected to the DV list, the DV Processor still gets the queue). Rule: everyone who passes `PaymentReviewPolicy::viewAny` (same gate as the queue) gets the queue; Messenger only: `/dv-finance/vouchers?status=for_finance_processing`; Finance: `/dv-finance/vouchers`. The new test was not run by the author (no project here): run `php artisan test --filter=DvFinanceTest`.
Second part of the fix (same day, seen in the browser: the "Payment reviews" tab did nothing for Finance because /dv-finance redirects them to the DV list): `DisbursementVoucherController::index` and `transmittals` send `can_reviews` (the `PaymentReview` viewAny gate); `DvNav` has a `showReviews` prop (default true) that hides the first tab; `vouchers/index.tsx` and `vouchers/transmittals.tsx` pass it and show a role-specific heading and hint for Messenger and Finance. Files: `components/dv-finance/dv-nav.tsx`, `pages/dv-finance/vouchers/index.tsx`, `pages/dv-finance/vouchers/transmittals.tsx`, plus one more test in `DvFinanceTest`. Not type-checked or run by the author: run `npm run build` and `php artisan test --filter=DvFinanceTest`.
Known: the Finance list shows every DV (one status filter at a time). A proper Finance queue (To receive / To pay) is NOT built; it needs `pages/dv-finance/index.tsx` and `PaymentReviewController.php`.

## Not in 7.3a (next: 7.3b)
PO "Payments" tab, dashboard widgets "DV processing status" and "Pending Finance returns", 7.3 steps in `NextStepRule`.

## Check in the browser
Messenger: DV in "For Finance Processing" shows the Finance card, record a handover with a PDF. Finance: confirm receipt, then disburse (try empty fields) or return. Processor: reopen, print, send. A fully delivered PO shows in PO list > Closed after the payment.