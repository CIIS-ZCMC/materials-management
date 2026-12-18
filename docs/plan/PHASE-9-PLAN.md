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
| Overdue POs (list + stat card) | BUILT | `delay.view` | verified, open POs; due date; `DeliveryTotals` | 9.1; since 8.3a the days and the past-grace split come from `PoTiming` (grace 7, provisional); since 8.3b a row says "Locked" where `DeliveryRule::isLocked` applies |
| Deliveries today + per-day chart | BUILT | `po.view` | `deliveries` (not voided), `date_received` | 9.1 |
| Top low-performing suppliers | BUILT (provisional measure) | section `suppliers` | overdue POs per supplier | 9.1 (refine with 8.x) |
| Property documentation pending | BUILT | section `property-documents` | `delivery_items`, `property_decisions`, `property_documents`, `PropertyBand::documents()` | 9.1 |
| Pending DVs | BUILT (by 7.2b, 2026-12-06) | section `dv-finance` | `disbursement_vouchers`: not printed, printed and ready to send, for Finance processing (`DashboardRepository::pendingDvCounts()`) | 7.2b |
| DV processing status | BUILT (7.3b, 2026-12-08) | section `dv-finance` | `DvStatus` counts, voided left out (`DashboardRepository::dvCountsByStatus()`); links to the DV list when `can_open` | 7.3b |
| PO and DV summary | BUILT as `payment_pipeline` (7.3b): deliveries with no DV yet, on a DV not paid yet, paid all time, each with count and amount | section `dv-finance` | one query, `DashboardRepository::paymentPipeline()` | 7.3b |
| Pending Finance returns | BUILT (7.3b): status = returned only, oldest first, days waiting, reason limited to 120 | section `dv-finance` | `DashboardRepository::returnedDvs()` | 7.3b |
| Open replacement requests | BUILT (8.2b, 2026-12-15) as `replacement_queue` | section `replacements` | `replacement_requests` not withdrawn and not received, by stage, oldest first (`DashboardRepository::replacementQueueCounts()` and `replacementQueueRows()`) | 8.2b |
| Termination requests | BUILT (8.1b, 2026-12-13) | section `cancellations` | POs `for_termination_approval` / `for_termination` | 8.1b |
| Waiting for you (card) | PLANNED, pass 3 of 9.1c | every user, shown only when something is waiting | batch version of `NextStepRule`, counted per step | **9.1c pass 3** |
| What's new (card + "+N new" pills + sidebar badges) | BUILT (9.1d, 2026-12-09) | `po.view` (POs, deliveries), section `dv-finance` (returned DVs), section `property-documents` (lines to decide); null for everyone else | `purchase_orders`, `deliveries`, `delivery_items`, `property_decisions`, `disbursement_vouchers`; window `dashboard.recent_hours` (48) | 9.1d |

## Wiring a placeholder later (add this line to the prompt of 7.2, 7.3, 8.1, 8.2)
> Also fill the dashboard widget "<title>": delete its entry from `config/dashboard.php` "placeholders", add a
> repository method in `DashboardRepository`, a private method and a key in `DashboardService::build()` (null when
> the user lacks the permission), a type in `dashboard-types.ts`, a component in `dashboard-widgets.tsx`, and a test
> in `DashboardTest`. Do not change the access rule of the dashboard page itself.

DONE in 8.3b (2026-12-14): the overdue list rows say "Locked" for a PO past grace with no reopen counting (same function as the PO page, no new widget, no change to `DashboardTest`; `tests/TestCase.php` turns the lock off for every test).

DONE in 8.3a (2026-12-11): `App\Support\PoTiming` holds the overdue logic (moved out of `DashboardService`), and the
PO list badge (`OverdueBadgeSlot`), the PO page badge and the Delays page use the same function (CONTEXT.md decision 67).

## PROVISIONAL definitions (config or code, all easy to change; none stored)
1. **Overdue** = verified, open PO, stored due date (extensions included) before today, not fully delivered.
   OPEN QUESTION (already in CONTEXT.md): after the due date, or after the last scheduled date?
   Days late are counted here from the stored due date and classified by `DeliveryTiming`; when 8.3 fills the PO list
   badge, both must use the same due date.
2. **Past grace** = `DeliveryTiming::fromDaysLate()` (the Flow C enum): more days late than
   `mms.delivery.grace_period_days`. Since 8.3a the default is 7 (PROVISIONAL; `grace_provisional` adds "(provisional)"
   to the card). Set to null, nothing is past grace and the card says so.
3. **Transaction** = one delivery (one IAR) that is not voided, counted on its date received. OPEN QUESTION:
   does MMS mean deliveries, POs created, or amounts of money?
4. **Low-performing supplier** = most overdue POs right now, shown with their share of the supplier's verified POs;
   needs `dashboard.supplier_min_pos` (3) verified POs. NOT counted yet: late deliveries of POs that are already
   closed, and partial lateness. OPEN QUESTION: what does MMS call "low performing"?
5. **Property pending** = same two states as step 6.2 (no active decision; active decision with a missing
   document). A closed PO does not hide a line (same default as 6.2).

## 9.1c Guided workflow, "Your next step" (pass 1 built 2026-12-03)

**Where it belongs.** Not Phase 7: it spans the PO, delivery, property and payment pages, while Phase 7 is DV and Finance only. Not a separate phase either: pass 3 is a dashboard card and it reuses the 9.1 pattern (the server is the gate). So it sits in Phase 9 as step 9.1c. Phase 7 and 8 steps keep their own scope and only ADD their steps to `NextStepRule` (one case and one test each).

**How it works.** `App\Support\NextStepRule` is pure: status + facts -> ONE step for this person, or null. The controller gathers facts from data the page already has, so the banner cannot disagree with the buttons. tone "action" = green banner (and a dot on the target tab); tone "wait" = grey banner (who has it now). No migration, no permission, no route. See CONTEXT.md decision 65.

| Pass | What | Status |
|---|---|---|
| 1 | PO page: banner, tab dot, `?tab=`; rule for the PO and for a delivery; `DeliveryController` sends `next_step` | DONE 2026-12-03 (21 + 5 tests passed, browser check working) |
| 2 | Banner on the Deliveries page (by-hand edit of `deliveries/show.tsx`); Property documents list and line page (decide, issue PAR/Sub-PAR or ICS, print, "next pending line"); DV & Finance pages (queue banner, DV page: the IAR transmittal once 7.2b exists) | DONE 2026-12-09 (NextStepRuleTest 39; whole run of 135 tests passed; browser check by the user: working) |
| 3 | Dashboard card "Waiting for you" (counts per step, gated like the 9.1 widgets, each count links to the PO list or page) and a PO list filter "waiting for me" | NOT built |

**Rules for every later step (add to the prompt of 7.2b, 7.3, 8.1, 8.2, 8.3):** add the steps of your new screen to `NextStepRule` (a case, a fact, a test in `NextStepRuleTest`), pass the fact from the controller that already builds the page, never add a permission for it, and keep the order of the work (delivery, documents complete, delivered quantities, property documents, payment review, DV).

**Added by 7.2b (2026-12-06):** the step `send_dv` (a printed draft DV: "Send the DV to Finance processing"; fact `dv_printed`, one case and one test). Passes 2 and 3 were postponed until 7.2b was done. Pass 2 was built 2026-12-09; pass 3 is still NOT built (parked until the Phase 8 steps exist, PHASE-8-PLAN.md section 9).

**7.3a (2026-12-07) added no step to `NextStepRule`.** 7.3b (BUILT 2026-12-08) adds four: Messenger records the handover (DV For Finance processing, no handover yet), Finance confirms receipt, Cashier marks the payment disbursed, DV Processor reopens a returned DV. Facts come from the controller that already builds the PO page. Note for pass 2 (DV & Finance pages): since the 7.3a menu fix, Messenger and Finance land on the DV list, not on the queue page, so a banner there belongs on the DV list and the DV page.

**8.2a (BUILT 2026-12-15) adds two:** `request_advance_notice` and `upload_advance_letter` (facts `can_notify_replacement`, `replacement_needs_notice`, `replacement_needs_letter`), for `replacement.notify` holders on a verified PO, after the termination steps. 8.2b (BUILT 2026-12-15) adds `complete_pull_out`, `record_retrieved` and `record_received`, and the widget "Open replacement requests" is real; the placeholders list in `config/dashboard.php` is now empty.

**8.3c (BUILT 2026-12-14) adds one:** `request_termination` (fact `can_request_termination`), shown instead of the waiting-for-delivery steps on a late PO past grace; hidden while a reopen counts.

**4.8a (BUILT 2026-12-17) changes the returned-PO steps:** the Admin-fix step is now Procurement's (fact `return_needs`: "Fix the documents", "Correct the PO details", both, or the general text), and the waiting step is `waiting_procurement`. What's new gained "PO returned to you" (`counts.returned`, holders of `po.edit` + `po.upload-files`).

**4.8b (BUILT 2026-12-17) adds two facts to `NextStepRule`, no new step:** `checklist_left` (required papers not marked) adds "Also mark the supplier papers checklist" to Procurement's submit and fix steps; `checklist_updated` (changed since the Reviewer's mark) or `checklist_left` adds a sentence to the Reviewer's review step. The controller that builds the PO page passes both.

**PROVISIONAL.** The wording of each step per role is a first proposal. Review it with MMS users.

## 9.1d What's new (built 2026-12-09)

**What it is.** The dashboard card "What's new", "+N new" pills on the stat cards and small number badges on the sidebar items, all from ONE definition of "new": created in the last `dashboard.recent_hours` hours (48). Nothing is stored; no migration, no permission, no route. The server is the gate (as in 9.1): a kind the person may not see is never read. See CONTEXT.md decision 66.

**How it fits with 9.1c.** "Waiting for you" (pass 3, NOT built) answers "what needs MY action"; "What's new" answers "what just appeared". They do not repeat each other. When pass 3 is built, mark a feed entry that is also a step for this person with the green "needs your action" dot; until then the feed has no dot.

**PROVISIONAL.** 48 hours, 10 entries and which events count are defaults to review with MMS users. Open: should a badge clear after the section is opened ("since my last visit" needs one stored timestamp per user and section, so a migration).

**Rule for later steps (7.x, 8.x):** a new kind of entry adds one count method and one row method to `DashboardRepository`, one case in `DashboardService::whatsNew()` behind the gate of its section, a key in `NavBadgeService` if its section has a sidebar item, and a test in `DashboardWhatsNewTest`.

## Not built
Charts library (none needed), date-range filter, export (Phase 9.2), per-user layout, auto-refresh.