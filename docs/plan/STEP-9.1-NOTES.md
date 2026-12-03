# STEP 9.1 (Dashboard widgets): hand-over notes

Built 2026-12-01 in a separate chat, WITHOUT PHP (nothing was run). Phase 7.1 is still going in another chat,
so this step touches almost nothing shared.

## Files (copy into the project, same paths)
NEW
- app/Http/Controllers/DashboardController.php
- app/Services/DashboardService.php
- app/Repositories/DashboardRepository.php   (concrete class, no interface, so AppServiceProvider is untouched)
- config/dashboard.php                       (NEW file, so config/mms.php is untouched)
- resources/js/components/dashboard/dashboard-types.ts
- resources/js/components/dashboard/widget-card.tsx
- resources/js/components/dashboard/dashboard-widgets.tsx
- tests/Feature/DashboardTest.php
- docs/PHASE-9-PLAN.md
REPLACED
- resources/js/pages/dashboard.tsx
ONE EDIT BY HAND
- routes/web.php: see routes-snippet.txt (one import, one line replaced). If 7.1 is also changing web.php, make
  this edit on top of THEIR version; it is two lines.

No migration, no new permission, no new section, no new library, no change to PROGRESS-owned code of other steps.

## Run order
    php artisan config:clear
    php artisan route:clear
    php artisan wayfinder:generate
    npm run build
    php artisan test --filter=DashboardTest

## Check in the browser (log in with the dummy users, password "password")
- DUMMY-0001 Admin: stat cards Open POs and Deliveries today, status bars, deliveries chart. No overdue list, no
  suppliers, no property card, no placeholders.
- DUMMY-0003 PO Reviewer: also Overdue POs (with the seeded dev POs some are late). Click a row: opens the PO.
- DUMMY-0004 Encoder / DUMMY-0005 Inventory Team: property card (Inventory Team); Encoder sees PO cards only.
- DUMMY-0002 Procurement / 0007 Finance / 0006 MMS Head: top low-performing suppliers (they hold suppliers.view or
  manage). Suppliers with fewer than 3 verified POs are not ranked.
- DUMMY-0008 DV Processor: four "Planned: step 7.x" cards. DUMMY-0003 PO Reviewer: Open replacement requests and
  Termination requests cards.
- A user with no job sees "There is nothing to show for your role yet" if they hold nothing at all.

## Things still not checked (no PHP in the writing session)
- Nothing was run. The tests use `Delivery::factory()->voided()` and the explicit `purchase_order_id`, `date_received`,
  `delivery_id`, `po_item_id`, `quantity`, `delivered_on` fields, read from the real factories.
- `->whereNot()` in the Inertia assertions needs a recent Laravel (it exists in 11/12). If it errors, replace it with
  `->where('widgets.po_status', fn ($v) => $v !== null)`.
- The overdue list uses `DeliveryTiming::fromDaysLate()` (same enum as Flow C). The dashboard still counts days late
  itself from the stored due date; when 8.3 fills the PO list badge, check both use the same due date.
- Enum names used: `DeliveryStatus::Voided`, `DeliveryItemStatus::Active`, `PropertyDecisionStatus::Active`,
  `PropertyDocumentStatus::Issued`, `PropertyBand::Par|Ics` and `PropertyBand::documents()`.

## Paste into PROGRESS.md (Phase 9 box and top of file)
Replace the line `- [ ] 9.1 Dashboard widgets` with:

    - [~] 9.1 Dashboard widgets. Built EARLY 2026-12-01 (before Phases 7 and 8 are finished), written without PHP, tests and browser check pending. NO migration, NO new permission, NO new section, no library. Real widgets: Open POs by status, verified POs by delivery progress, Overdue POs, Deliveries today and per day, Top low-performing suppliers, Property documentation pending. PLACEHOLDER cards (config/dashboard.php) for Pending DVs (7.2), DV processing status, PO/DV summary and Finance returns (7.3), Open replacement requests (8.2), Termination requests (8.1): each step deletes its placeholder and wires the real widget. New: `DashboardController`, `DashboardService`, `DashboardRepository`, `config/dashboard.php`, `components/dashboard/*`, `DashboardTest`, `docs/PHASE-9-PLAN.md`. Changed: `routes/web.php` (`dashboard` now a controller route, same name), `pages/dashboard.tsx`. Provisional definitions (overdue, transaction, low-performing supplier) are listed in docs/PHASE-9-PLAN.md. CONTEXT.md decision: see below.

## Paste into CONTEXT.md (new decision, use the next free number)
    N. **Dashboard (step 9.1, built early 2026-12-01):** open to every logged-in user (decision 13 unchanged), so `DashboardService` is the access gate: a widget the user may not see is null and its data is never read (po.view: status and deliveries widgets; delay.view: overdue; section suppliers: supplier ranking; section property-documents: property pending; placeholders follow the section of the future widget). Everything is derived at page load, nothing stored. PROVISIONAL: overdue = verified, open PO, stored due date before today, not fully delivered (open question due date vs last scheduled date stays open); past grace only when `mms.delivery.grace_period_days` is set; transaction = non-voided delivery counted on its date received; low-performing supplier = most overdue POs now, minimum `dashboard.supplier_min_pos` verified POs. Placeholders for later steps live in `config/dashboard.php`; the step that builds a widget removes its placeholder and adds the real widget plus a test. No change to `config/mms.php`, `config/mms_access.php` or `AppServiceProvider`.
