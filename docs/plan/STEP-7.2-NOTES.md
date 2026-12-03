# Step 7.2 notes (Generate the DV)

Written 2026-12-03 without Laravel: every PHP file passed `php -l`, every React file was parsed (not type-checked), and the money maths and the number format were run once on their own against the workbook sample. The Pest tests were NOT run.

## Copy the files
Copy the folders of `mms-step-7-2.zip` into the project (same paths). Files that REPLACE yours:
`config/mms.php`, `config/mms_access.php`, `routes/web.php` (built on the web.php you attached, 7.1 + 9.1 + 7.2), `app/Enums/DvStatus.php`, `app/Support/DeliveryRule.php`, `app/Support/DeliveryDocumentRule.php`, `app/Support/PaymentReadinessRule.php`, `app/Services/PaymentReviewService.php`, `app/Http/Controllers/PaymentReviewController.php`, `resources/js/components/payment-reviews/payment-shared.tsx`, `po-payment-actions.tsx`, `resources/js/pages/dv-finance/index.tsx`, `resources/js/pages/payment-reviews/show.tsx`.
Everything else is new.

## PowerShell
```
composer dump-autoload
php artisan config:clear
php artisan route:clear
php artisan migrate
php artisan db:seed --class=RolePermissionSeeder
php artisan wayfinder:generate
npm run build
```
Then restart `composer dev`. Tests (Pest direct, because of the dompdf memory note):
```
php -d memory_limit=-1 vendor/bin/pest tests/Feature/DisbursementVoucherTest.php
php -d memory_limit=-1 vendor/bin/pest tests/Feature/PaymentReviewTest.php tests/Unit/StatusModelTest.php
```
(StatusModelTest may be under tests/Feature; use its real path.)

## By hand (two small edits)
1. Sidebar: add the "DV Numbers" item for Admin, next to "IAR numbers" and "Property numbers" in `resources/js/components/app-sidebar.tsx` (section `dv-numbers`, address `/admin/dv-numbers`). I did not have that file; attach it next time and I will give the full file. Until then open `/admin/dv-numbers` by typing it. Also add `'dv' => 'DV numbers'` to `MmsAccess::MODULE_LABELS` if your role screen lists permissions by label (same hand edit as `iar` in 5.1).
2. Dashboard: in `config/dashboard.php` change the "Pending DVs" placeholder `'step' => '7.2'` to `'step' => '7.2b'`. The real widget is not built (needs your 9.1 files).

## Existing tests that could break
- `StatusModelTest`: DvStatus gained `Voided` (reachable from Draft, so the "every status can be reached" test still holds). Expect no failure.
- A test that counts permissions or lists the Admin permissions (41 to 42): if one fails, change the number.
- `PaymentReviewTest`: should not change (no DV exists in those tests).
- `DeliveryTest` and `DeliveryDocumentTest`: only if they void or reopen a delivery that is on an active DV; none does before 7.2.

## What was and was not run
Run: `php -l` on all PHP files; esbuild parse of all TSX files; the amount rule and number format on the workbook sample (720,000.00 gives 36,000.00, 6,428.57, 32,142.86, due 645,428.57). NOT run: migrations, Pest, the pages in a browser, `tsc`.

## Things to know
- The review page, DV page and PO page read the DV state from the server; hiding a button is for convenience only (Policy + `DvRule` decide, the Service asks again under the locks).
- Void order matters: the DV is voided, then its number; both inside one transaction.
- Non-VAT suppliers get a 5% VAT row because the workbook does; it looks wrong (question M7). Change or remove the row in `dv.tax.types.non_vat.rows`.
