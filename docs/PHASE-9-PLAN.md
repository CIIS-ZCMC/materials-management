# PHASE 9: Dashboard (9.1 built early, 2026-12-01)

Built while Phase 7.1 was still running in another chat. Only READS existing data; no migration, no new permission,
no new menu section, no library, no change to `AppServiceProvider`, `config/mms.php` or `config/mms_access.php`.
Written without PHP in the writing session: run the tests first (see STEP-9.1-NOTES.md).

## How it works
- Route `dashboard` (same name as before) -> `DashboardController` -> `DashboardService` -> `DashboardRepository`.
- Everything is derived on page load (decision 1.4 and 9): nothing stored, no scheduler.
- The page is open to every logged-in user (decision 13), so **the service is the gate**: a widget the user may not
  see is `null` and its data is never read. React does not check permissions.
- Widgets for steps that do not exist yet are cards in `config/dashboard.php` ("placeholders"), shown only to users of
  the section that will own the real widget.

## Widgets
| Widget | Status | Who sees it | Data source | Filled by |
|---|---|---|---|---|
| Open POs (stat card) + Open POs by status + Verified POs by delivery progress | BUILT | `po.view` | `purchase_orders`, `DeliveryTotals::progressFor()` | 9.1 |
| Overdue POs (list + stat card) | BUILT | `delay.view` | verified, open POs; due date; `DeliveryTotals` | 9.1 (grace display: 8.3 may refine) |
| Deliveries today + per-day chart | BUILT | `po.view` | `deliveries` (not voided), `date_received` | 9.1 |
| Top low-performing suppliers | BUILT (provisional measure) | section `suppliers` | overdue POs per supplier | 9.1 (refine with 8.x) |
| Property documentation pending | BUILT | section `property-documents` | `delivery_items`, `property_decisions`, `property_documents`, `PropertyBand::documents()` | 9.1 |
| Pending DVs | PLACEHOLDER | section `dv-finance` | DV table | **7.2** |
| DV processing status | PLACEHOLDER | section `dv-finance` | `DvStatus` counts | **7.3** |
| PO and DV summary | PLACEHOLDER | section `dv-finance` | POs + DVs | **7.3** |
| Pending Finance returns | PLACEHOLDER | section `dv-finance` | DVs with status `returned` | **7.3** |
| Open replacement requests | PLACEHOLDER | section `replacements` | replacement records | **8.2** |
| Termination requests | PLACEHOLDER | section `cancellations` | POs `for_termination_approval` / `for_termination` | **8.1** |

## Wiring a placeholder later (add this line to the prompt of 7.2, 7.3, 8.1, 8.2)
> Also fill the dashboard widget "<title>": delete its entry from `config/dashboard.php` "placeholders", add a
> repository method in `DashboardRepository`, a private method and a key in `DashboardService::build()` (null when
> the user lacks the permission), a type in `dashboard-types.ts`, a component in `dashboard-widgets.tsx`, and a test
> in `DashboardTest`. Do not change the access rule of the dashboard page itself.

Step 8.3 also fills the empty `OverdueBadgeSlot` on the PO list; it should use `DeliveryTiming` too (see open
question 1).

## PROVISIONAL definitions (config or code, all easy to change; none stored)
1. **Overdue** = verified, open PO, stored due date (extensions included) before today, not fully delivered.
   OPEN QUESTION (already in CONTEXT.md): after the due date, or after the last scheduled date?
   Days late are counted here from the stored due date and classified by `DeliveryTiming`; when 8.3 fills the PO list
   badge, both must use the same due date.
2. **Past grace** = `DeliveryTiming::fromDaysLate()` (the Flow C enum): more days late than
   `mms.delivery.grace_period_days`. While that is null (not decided), nothing is past grace and the card says so.
3. **Transaction** = one delivery (one IAR) that is not voided, counted on its date received. OPEN QUESTION:
   does MMS mean deliveries, POs created, or amounts of money?
4. **Low-performing supplier** = most overdue POs right now, shown with their share of the supplier's verified POs;
   needs `dashboard.supplier_min_pos` (3) verified POs. NOT counted yet: late deliveries of POs that are already
   closed, and partial lateness. OPEN QUESTION: what does MMS call "low performing"?
5. **Property pending** = same two states as step 6.2 (no active decision; active decision with a missing
   document). A closed PO does not hide a line (same default as 6.2).

## Not built
Charts library (none needed), date-range filter, export (Phase 9.2), per-user layout, auto-refresh.