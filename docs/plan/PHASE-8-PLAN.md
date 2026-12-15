# PHASE-8-PLAN: Exception flows (Flow A cancellation, Flow B replacement, Flow C delay monitoring)

**Written 2026-12-10 (step 8.0, planning only: nothing built, no project file changed).**
Replaces Phase 8 of DEVELOPMENT-GUIDE.docx (written 2026-11-12, before Phases 4 to 9 existed). Where this file differs from the guide, this file wins.
Sources: the final flowchart `MMS_PO_to_DV_Workflow.pdf` (Flow A, B, C and the system-wide requirements; it wins over the briefing), the briefing `MMS_PO_to_DV_Briefing.pdf` (slides 13 to 15 and 19), CONTEXT.md (decisions 1 to 66), PROGRESS.md (to 2026-12-10), PHASE-7-PLAN.md, PHASE-9-PLAN.md, and the `app` and `config` folders of the project (zip uploaded 2026-12-10).
Same use as before: one step per chat, attach CONTEXT.md and PROGRESS.md (updated after the previous step) plus the files listed in the step.

**Checked against the project zips on 2026-12-10 (`app`, `config`, `routes`, `database/migrations` and `resources`):** the enums, `StatusTransition`, `PoClosingRule`, `DeliveryRule`, `DeliveryItemRule`, `NextStepRule::resolve()`, the document types, the delivery config, the payment-readiness checks, the routes, the migration list, the three placeholder pages and the `OverdueBadgeSlot`. The corrections found are already applied below (marked "CHECKED"). **Not read:** the `tests` folder, the full controllers and policies (`PurchaseOrderController::nextStep()` and the PO policy), so each step still starts by reading the files it names. Every step must not invent a status, permission, config key or component that already exists under another name.

---

## 1. Where we are

| Item | Status |
|---|---|
| Phases 0 to 7 | Done (DV, handover, Finance, closing the PO included). |
| 9.1, 9.1c passes 1 and 2, 9.1d | Done. Dashboard, "Your next step" banners, "What's new" card and sidebar badges. 9.1c pass 3 ("Waiting for you") is NOT built. |
| Full test run 2026-12-10 | All passed except the 3 known kit failures. |
| Already in place for Phase 8 (CHECKED in the code) | PO statuses `for_termination_approval`, `for_termination`, `cancelled`, `terminated` with their allowed moves (`PurchaseOrderStatus::allowedNext()`); `ReplacementStatus` (for_replacement -> replaced); `StatusTransition::apply()` and `Audit`; 42 permissions, among them `cancel.initiate`, `cancel.finalize`, `replacement.initiate`, `.notify`, `.pullout-form`, `.receive`, `delay.view`, `delay.request-termination`, `extension.manage` (all in the PO Reviewer job); `cancel.approve` is RETIRED; sections `cancellations`, `replacements`, `delays` (three placeholder pages under "Exceptions"); config `delivery.grace_period_min_days` 3, `grace_period_max_days` 7 and `grace_period_days` (null unless `MMS_GRACE_PERIOD_DAYS` is set in .env); `DeliveryTiming::fromDaysLate()`; **`DeliveryRule::PO_STATUSES = [Verified]`: a PO already refuses new deliveries from `for_termination_approval` on, and `DeliveryItemRule` reads the same list**; **`PoClosingRule` already treats cancelled and terminated as "ended early" (it closes when every delivery with quantity is paid, at once if there is none)** and `DeliveryService::void()`, `DeliveryDocumentService` and the DV service already call `PoClosingRule::sync()`; **`PoDocumentType` and the config already have `notice_of_termination` and `pull_out_form` (stage `exception`, not selectable yet), `supporting_document` (stages po and delivery) and `advance_notice_letter` (stage `delivery`)**; the event pattern (`PoVerified`, `PoEscalated`, `DvReturned`, ...: a plain class dispatched by the service after commit, no listener yet); `NavBadgeService`; dashboard placeholder cards `termination_queue` (8.1) and `open_replacements` (8.2) in `config/dashboard.php`; the empty `OverdueBadgeSlot` on the PO list (8.3, not checked). |
| Not in place (CHECKED) | No table, model, service or controller for Flow A or Flow B (the newest migration is `2026_12_07_100000_add_finance_steps_to_disbursement_vouchers`; the only exception-related table is `po_extensions`). `NextStepRule::resolve()` has no case for `for_termination_approval` or `for_termination` (it returns null for them). The three pages under "Exceptions" are plain `Route::inertia(...)` lines in `routes/web.php` (about lines 270 to 281) showing a `ComingSoon` card, so each step replaces its line with a controller. `OverdueBadgeSlot` is an empty `<span>` with NO props, placed in three spots (PO list table cell, PO list card cell, PO page header). Also missing: the Notice and Pull-Out Form records, the reopen record and its permission, the real grace value, the Delays list. |

Numbers to remember: decisions run to **72** (72 = 8.2a replacement request; 71 = 8.3c); **the next one is 73**. (Original text: decisions ran to 70 and the next one was 71.) (Note: CONTEXT.md has 65 = "Your next step" and 65a = UI polish after 7.2.) Test helper prefixes already used: `delivery*`, `ddoc_`, `po_doc_*`, `po_types_*`, `ditem_`, `ditem2_`, `damt_`, `dfull_`, `prop_`, `pprint_`, `dvrev_`, `dv_`, `dvprint_`, `dvfin_`, `wn_`; proposed for Phase 8: `delay_` (8.3), `term_` (8.1), `repl_` (8.2). Permissions: **43 since 8.3b** (check with `php artisan mms:access-matrix`); Phase 8 added ONE (`po.reopen`, step 8.3b). Audit event names already taken include `po_closed` and `po_reopened` (the second means "closed_at cleared", NOT the Head of MMS reopening access).

---

## 2. What the sources say

### 2.1 Flow A, cancellation (final flowchart; the briefing has no approval gate)
Recommendation to Terminate -> an end-user submits a request for a Notice of Termination (the PDF itself asks "is this the same role as the Initiator?") -> MMS verifies the report or supporting information -> **the approving authority (HOPE / Head / MCC) approves or disapproves (NEW in the final)** -> the system emails the Legal Office to obtain the Notice of Termination (button; the email carries an upload link) -> Legal provides the Notice, uploaded through that link -> MMS updates the PO to Cancelled or Terminated and uploads the other documents.
Not stated by the PDF: what disapproval does, whether verification comes before approval, who "Head" is, the difference between Cancelled and Terminated.

### 2.2 Flow B, replacement (briefing order; the final only adds the Advance Notice Letter upload)
MMS contacts the Supplier about the issue -> MMS selects the PO and the items -> the system sends an advance notice / recommendation "from OMCC" to the Supplier -> the Advance Notice Letter from OMCC is uploaded (the final files it under termination documentation; to confirm) -> MMS completes the Pull-Out Form -> the Supplier retrieves the item -> MMS updates the PO/item: replacement received, with remarks and dates. Triggered during inspection (Part 2) or any time the specs were checked incorrectly. No re-inspection step (flagged in the briefing, slide 19). "OMCC" is not explained (probably the Office of the Medical Center Chief; unconfirmed).

### 2.3 Flow C, delayed and incomplete deliveries
The system shows the delayed-delivery day count and an on-time / overdue indicator from the delivery term. Final additions: a grace period of 3 to 7 calendar days after the due date (status updates and monitoring continue, automatic reminders), after which **access auto-closes unless reopened by the Head of MMS**. MMS waits, then requests a Notice to Terminate from Legal. The DV is forwarded to Accounting only when delivery and supporting documents are complete (built in Phase 7). An approved extension moves the due date (built in 3.5). Note: in the diagram, Flow C goes straight to Legal; whether it also passes the Flow A approval gate is not stated.

### 2.4 What the system already holds (read, do not rebuild)
- Statuses and their allowed moves (decision 17), the audit log, `StatusTransition::apply()` (locks the row, checks move and reason, logs).
- Dashboard: "Overdue POs" and "Past grace" are already derived from the stored `due_date` (extensions included) with `DeliveryTiming::fromDaysLate()`; while `grace_period_days` is null nothing is past grace and the card says so.
- `NextStepRule` (pure: status + facts -> one step) and the banner; every new screen ADDS cases and tests there and never adds a permission for it (PHASE-9-PLAN, 9.1c rules).
- 9.1d rule: a new kind of entry adds one count method and one row method to `DashboardRepository`, one case in `DashboardService::whatsNew()` behind the gate of its section, a key in `NavBadgeService` if its section has a sidebar item, and a test in `DashboardWhatsNewTest`.
- Wiring a placeholder (PHASE-9-PLAN): delete its entry in `config/dashboard.php`, add a repository method, a private method and key in `DashboardService::build()` (null when the user lacks the permission), a type in `dashboard-types.ts`, a component in `dashboard-widgets.tsx`, a test in `DashboardTest`.

---

## 3. Carry-over notes (do not lose them)

1. CHECKED: `PoClosingRule` already closes a cancelled or terminated PO (see section 1) and `DeliveryService::void()` already calls it. 8.1b only has to call `PoClosingRule::sync($po)` (or `PurchaseOrderService::syncClosed()`) inside the transaction that finalizes the request, with the PO locked, and test it. No change to the rule is planned.
2. Decision 12 says `cancel.finalize` covers BOTH cancellation and overdue termination. Keep it.
3. The retired permission `cancel.approve` stays retired. The approval decision is recorded by a `cancel.finalize` holder (default T3). If MMS later says the approving authority logs in, the change is ONE rule (`TerminationRule::canDecide()`) plus one permission.
4. CHECKED: `DeliveryRule::PO_STATUSES = [Verified]` and `DeliveryItemRule` already refuse deliveries and delivered-quantity changes for every other PO status, so "cancelled stops accepting deliveries" is already true (and from `for_termination_approval` on). Do NOT create a second rule class. The grace-period lock of 8.3b is added to the SAME two places (one helper in `DeliveryRule`, read by `DeliveryItemRule`), so the two reasons for blocking cannot disagree. A disapproval returns the PO to Verified, so deliveries resume.
5. The 9.1 dashboard's overdue logic and the PO list badge (8.3a) must use the SAME function (see 8.3a), as PHASE-9-PLAN already warns.
6. The sheet has per-line columns SUPPLIER CANCELLED and ZCMC CANCELLED (a PO can be partly cancelled). 8.1 cancels the WHOLE PO (default T5); delivered quantities stay payable.
7. Emails are Phase 11: where the flow says "email" or "auto-reminder", fire a Laravel event and record a timestamp only.
8. The Advance Notice Letter (OMCC) is an optional document of the `delivery` stage in `config/mms.php` (decision 48). 8.2a gives it the stages `['delivery', 'exception']` so Flow B can use it too; do not remove the delivery use until MMS answers M10.

---

## 4. PROVISIONAL defaults (build now, confirm with MMS later)

These are NOT final. Every one lives in config or in one Rule class, so MMS's answer is a configuration change, not a rewrite. Each new record stores `rule_provisional` where a rule could change.

| # | Question | Provisional default |
|---|---|---|
| **T1** | Shape of Flow A | ONE table `termination_requests`; a PO can have many over time (a disapproved request ends, a new one may follow) but only ONE open request at a time. The stage of a request is DERIVED from its dates (requested, verified, sent for approval, decided, sent to Legal, notice received, finalized). The PO status stays the single stored state. |
| **T2** | Order | request received -> MMS verifies (note) -> "Send for approval" (PO `verified` -> `for_termination_approval`, reason) -> decision recorded: approved -> `for_termination`; disapproved -> back to `verified` with a reason and the request ends -> "Send to Legal" (event + date) -> Notice of Termination uploaded -> finalize `cancelled` or `terminated` (reason). MMS may withdraw before the decision (back to `verified`, reason). |
| **T3** | Who decides | MMS records the decision of the approving authority (HOPE / MMS Head / MCC, picked from a short list plus "other"), with date, reference text and note. Recorded by a `cancel.finalize` holder. No new permission. |
| **T4** | Requester | The end-user request is typed in (name, office, date received, reason) by a `cancel.initiate` holder; the end-user does not log in. |
| **T5** | Cancelled vs Terminated | Cancelled = withdrawn by MMS/ZCMC; Terminated = supplier default. A request that starts from Flow C is pre-set to Terminated. The person who finalizes chooses. Whole PO only; delivered quantities stay payable. |
| **T6** | New deliveries | CHECKED: already blocked by `DeliveryRule::PO_STATUSES = [Verified]` from `for_termination_approval` on, and until a disapproval returns the PO to Verified. Nothing to build except a test and a clear message in the Termination tab. |
| **T7** | "Email Legal" | A button that fires `NoticeToTerminateRequested` and stores `legal_requested_at`. The upload is done by MMS on Legal's behalf (the link comes with Phase 11). |
| **C1** | Grace period | One fixed value, **7** (inside 3 to 7; the longest, so nothing locks earlier than needed). The config already reads `MMS_GRACE_PERIOD_DAYS`; 8.3a either sets it in `.env` or changes the default to 7 (say which, and which tests depend on null), with `delivery.grace_provisional` = true. Per-PO values are not built. |
| **C2** | "Access auto-closes" | After the grace period, a PO that is NOT fully delivered refuses new deliveries and new delivered-quantity updates (one helper in `DeliveryRule`, read by `DeliveryItemRule`). Everything about already delivered quantities (documents, property papers, DV, payment) keeps working. A switch `delivery.lock_after_grace` (true) turns the lock off. |
| **C3** | Reopen | The MMS Head reopens a locked PO with a written reason: a stored record (table `po_access_reopens`) with `valid_until` = today + `delivery.reopen_days` (7). After that date the PO locks again unless an approved extension or a new reopen applies. New permission `po.reopen` (MMS Head). Audit event `po_access_reopened` (NOT `po_reopened`, which already means "closed_at cleared"). |
| **C4** | "Overdue" | Same as 9.1: verified, open PO, stored due date (extensions included) before today, not fully delivered. Open question M9 (after the due date or after the last scheduled date). |
| **C5** | Reminders, 3-day notice, supplier warnings | NOT built (Phase 11). Only the data they need (days late, due date) is shown. |
| **C6** | Termination from a delay | The Flow C button "Request Notice to Terminate" creates a Flow A request with origin `delay`. It goes through the SAME approval (`termination.delay_needs_approval` = true; one config switch if MMS says it goes straight to Legal). Allowed only when the PO is past the grace period (`termination.request_after_grace` = true). |
| **R1** | Shape of Flow B | `replacement_requests` (one per case: PO, reason, dates) + `replacement_items` (one per delivered line and quantity, with the stored `ReplacementStatus`). The steps between are DATES, not statuses: supplier contacted, advance notice, Pull-Out Form completed, supplier retrieved, received. |
| **R2** | Order | contact supplier (date, note) -> select PO and delivered lines and quantities -> `for_replacement` -> advance notice (event + upload of the Advance Notice Letter) -> Pull-Out Form (printed from the system) -> supplier retrieved (date) -> replacement received (date, remarks) -> `replaced`. |
| **R3** | Quantities and money | A replacement request does NOT change delivered totals or payment. A replacement received is recorded on the item only (no new delivery and no new IAR). |
| **R4** | When allowed | On a PO that has delivered lines and is not closed (`replacement.allow_after_closed` = false). |
| **R5** | Re-inspection | NOT in the flow. A disabled placeholder (`replacement.reinspection_required` = false) and a nullable "inspected on / remarks" field on receipt, clearly marked. |
| **R6** | Payment review | An open replacement on the PO is shown as a WAIVABLE check in the 7.1 readiness checks (like `property_docs`). CHECKED: the checks are a config list (`payment_review.checks`) but their KEYS are fixed in code (`PaymentReadinessRule` is the only class that reads them), so this needs a code change plus a config line. Built only in 8.2b, and only after asking me. |

---

## 5. Statuses, permissions, sections, tables, config

### 5.1 Statuses
No new stored status. PO: `verified -> for_termination_approval -> for_termination | verified; for_termination -> cancelled | terminated` (decision 17). Replacement item: `for_replacement -> replaced`. A written reason is required for: for_termination_approval, disapproval, withdrawal, cancelled, terminated. Derived (never stored): request stage, overdue / past grace (`DeliveryTiming`), "locked after grace", "open replacement".

### 5.2 Permissions
Existing and enough: `cancel.initiate` (raise, verify, send for approval, withdraw, Send to Legal), `cancel.finalize` (record the decision, upload the Notice, finalize), `delay.view`, `delay.request-termination`, `replacement.initiate`, `.notify`, `.pullout-form`, `.receive`. **One new: `po.reopen`** (8.3b; MMS Head role; added to section `delays`; 42 -> 43). Look for an existing name first (`php artisan mms:access-matrix`).

### 5.3 Sections
Existing: `cancellations`, `replacements`, `delays`. No new section.

### 5.4 Tables (all new; migrations in the steps)
`termination_requests` (8.1a), `po_access_reopens` (8.3b), `replacement_requests` and `replacement_items` (8.2a). **No new document types are needed (CHECKED):** `notice_of_termination` and `pull_out_form` already exist with stage `exception` (not selectable in the upload form yet: 8.1b and 8.2b make that stage selectable on their own tabs); `supporting_document` gets the extra stage `exception` (8.1b); `advance_notice_letter` gets `['delivery', 'exception']` (8.2a).

### 5.5 Config keys (all new, in `config/mms.php`, marked provisional)
`delivery.grace_period_days` (default 7 or `.env`, see C1; was null), `delivery.grace_provisional` true, `delivery.lock_after_grace` true, `delivery.reopen_days` 7; `termination.provisional` true, `termination.default_kind_for_delay` terminated, `termination.delay_needs_approval` true, `termination.request_after_grace` true; `replacement.provisional` true, `replacement.reinspection_required` false, `replacement.allow_after_closed` false, `replacement.print.*` (form text and signatory names, from the sample, like `property.print.*`). (The key `termination.block_deliveries_from` of the first draft is dropped: see T6.)

---

## 6. Questions for MMS (none blocks the build; defaults above)

| # | Question | Who to ask | Default built |
|---|---|---|---|
| M1 | Who may raise a Recommendation to Terminate? Is the end-user who submits the request the same person or role? | MMS Head | T4: a `cancel.initiate` holder types it in |
| M2 | Does the approving authority (HOPE / Head / MCC) log in, or does MMS record the decision? What is "Head" (Head of MMS?) and which of the three applies when? | MMS Head | T3: MMS records it |
| M3 | On disapproval: back to Verified? May a new request follow at once? | MMS Head | T2: back to Verified; a new request is allowed |
| M4 | Cancelled vs Terminated: what exactly is the difference? | MMS Head, Legal | T5 |
| M5 | Does a termination from an overdue PO (Flow C) pass the same approval? The Flow C diagram goes straight to Legal. | MMS Head | C6: same approval, one switch |
| M6 | Can a PO be cancelled in part (per line, as the sheet's SUPPLIER CANCELLED / ZCMC CANCELLED columns suggest)? | MMS | T5: whole PO only |
| M7 | Grace period: one number or per PO (3 to 7)? When do the reminders go out? | MMS Head | C1: fixed 7 |
| M8 | What does "access auto-closes" lock? How long does a reopen last? Who may reopen (Head of MMS only)? | MMS Head | C2, C3 |
| M9 | Overdue after the due date or after the last scheduled date? | MMS | C4: due date |
| M10 | What is OMCC? Is the Advance Notice Letter a delivery document, a Flow B document, or both? | MMS | R2; delivery use kept |
| M11 | Replacement: is the item re-inspected? Does the replacement get a new IAR? Is the rejected item paid? Can a closed (paid) PO still get a replacement? | MMS, Accounting | R3, R4, R5 |
| M12 | The Pull-Out Form: a blank or scanned sample, its fields, who signs, is it numbered? | MMS | R2 (needed before 8.2b) |
| M13 | Terminated while partly delivered: what happens to the paid and unpaid deliveries? | Accounting | T5: delivered stays payable |
| M14 | After a reopen, may MMS record deliveries again with no new due date, or must the extension be recorded first? | MMS Head | C3 |

---

## 7. Paste at the top of every session

> Attach CONTEXT.md and PROGRESS.md (the latest ones), this PHASE-8-PLAN.md, and the final flowchart `MMS_PO_to_DV_Workflow.pdf` (Flow A, B, C; it wins over the briefing).
>
> I'm Vvv, building the MMS Procurement Monitoring System (Laravel + React/Inertia starter kit, TypeScript, Tailwind, Spatie permissions, MySQL) for the Materials Management Section at ZCMC. I'm new to React, so explain React and Inertia parts briefly in plain words.
>
> Rules: (1) Work only on the step named below. Do not change completed steps except where this step needs it. (2) Give complete files with full paths, only new or changed files, and exact PowerShell commands (config:clear, route:clear, wayfinder:generate, npm run build, restart composer dev). (3) Follow CONTEXT.md; if something is missing or conflicts, ask me before guessing. (4) No email: where the flow says "email", fire a Laravel event and record a timestamp only. (5) BEFORE CODING, read the files named in the step, then show me the migrations, permissions, routes and rules you will add and which existing tests could break, and WAIT for my OK. Keep every unconfirmed rule provisional in config/mms.php, marked in the docs.
>
> Decisions go up to 66; number new ones from 67. Project rules to keep: Controller -> Service -> Repository, Policies and Form Requests; rules in `App\Support\*Rule` classes used by both Policy and Service; every status change through `StatusTransition::apply()`; audit through `App\Support\Audit`; derived values are computed, never stored; PO row locked first; the server decides and React draws; add the steps of your new screen to `NextStepRule` (a case, a fact, a test); no permission is added for a banner; use existing components (`next-step-banner`, `page-tabs`, `WidgetCard`, `StatCard`). At the end give paste blocks (a PROGRESS line, a "Step 8.x checks" list, a CONTEXT decision) and do NOT rewrite PROGRESS.md or CONTEXT.md.

---

## 8. Steps

Order of the steps and why: see section 9. Sizes are kept small on purpose (one chat each).

### 8.0 Plan (this file)
**Status: DONE 2026-12-10.** Nothing built. Add the entries of section 10 to PROGRESS.md and CONTEXT.md.

---

### 8.3a Delay indicator, Delays list, grace value (no migration, no permission)

**Status: DONE 2026-12-11** (PoTimingTest 9, DelayTest 14 passed; DashboardTest, PurchaseOrderListTest and PoExtensionTest rerun and passed; browser check by the user: working; CONTEXT.md decision 67). The function is `App\Support\PoTiming`. Deviations from the prompt below: the grace 7 is the default in `config/mms.php` (not set in .env); the PO page badge sits on the Details tab next to Due date, not in the header; `DelayRepository` is concrete with no interface; the Closed view of the PO list shows no badge; the badge is visible to every `po.view` user and days are calendar days (user choices a and b).
**Dependencies:** 9.1 (the overdue logic), 3.5 (extensions).

**Attach:** CONTEXT.md, PROGRESS.md, this plan, PHASE-9-PLAN.md, final flowchart (Flow C); `app/Enums/DeliveryTiming.php`, `config/mms.php`, `app/Services/DashboardService.php`, `app/Repositories/DashboardRepository.php`, `app/Support/DeliveryTotals.php`, `PurchaseOrderController.php`, `PurchaseOrderRepository.php` (+ interface), `resources/js/pages/purchase-orders/index.tsx` and `show.tsx`, the file that defines `OverdueBadgeSlot`, `resources/js/pages/exceptions/delays/index.tsx`, `routes/web.php`, `config/mms_access.php`, `tests/Feature/DashboardTest.php`.

**Prompt**
```
Step 8.3a of the MMS project: the delay indicator everywhere, the Delays list, and the grace value. Read CONTEXT.md decisions 17, 20, 63 and PHASE-9-PLAN.md (provisional definitions 1 and 2) first.
GOAL: a PO that is past its due date shows "Overdue N days" (and "Past grace" after the grace period) on the PO list, the PO page and the dashboard, computed by ONE function so they never disagree.
DO, in this order (read the files first, then show me the plan and WAIT):
1. ONE support class (name it after what you find, for example App\Support\PoTiming) that takes due date, delivery progress, today and the grace value and returns days late, the DeliveryTiming case and days until due. Move the private overdue logic of DashboardService onto it; the dashboard behaviour and its tests must not change.
2. Config: the grace value 7 (provisional, inside 3 to 7). The config already reads MMS_GRACE_PERIOD_DAYS from .env: either set it there or make 7 the default in config/mms.php, and say which, and which existing tests assume null. Add delivery.grace_provisional = true. Say which dashboard text changes ("Grace period not set").
3. An OverdueBadge component. The existing OverdueBadgeSlot (resources/js/components/purchase-orders/overdue-badge-slot.tsx) has NO props and is placed in three spots (the table cell and the card cell of purchase-orders/index.tsx, and the header of purchase-orders/show.tsx): give it props (timing and days late, nothing else) so only those spots and this one file change. The PO list query (PurchaseOrderRepository) selects only due_date, so the controller must add the timing for the VISIBLE page only, with ONE batch call (DeliveryTotals::progressFor) and the shared function of point 1, never a query per row. Only for verified, open POs that are not fully delivered.
4. The Delays page /exceptions/delays (replace the plain Route::inertia with a controller, service and repository; section delays, permission delay.view): a list of overdue POs, most late first, filter overdue / past grace, search by PO or supplier, link to the PO. NO action buttons yet (8.3c adds Request Notice to Terminate).
5. Tests (prefix delay_): the function (pure, with a grace of null, 3, 7), the list badge, the page for delay.view only, no N+1 on the list; rerun DashboardTest and the PO list tests, and say which could change BEFORE building.
6. Keep: no migration, no new permission, no lock yet, no emails. Do not touch the access rule of the dashboard.
Give paste blocks as in the project rules.
```
**Done when:** a PO past its due date shows Overdue on the list, the PO page and the dashboard with the same number of days; an approved extension clears it; the Delays page lists it.

---

### 8.1a Termination request: record, verify, send for approval, decision

**Status: not started.** One migration (`termination_requests`), no permission, no new route name outside the PO page actions.
**Dependencies:** statuses (1.4), PO page, `NextStepRule`.

**Attach:** CONTEXT.md, PROGRESS.md, this plan, final flowchart (Flow A); `app/Enums/PurchaseOrderStatus.php`, `app/Support/StatusTransition.php`, `app/Support/Audit.php`, `app/Support/PoClosingRule.php`, `app/Services/PurchaseOrderService.php`, `app/Http/Controllers/PurchaseOrderController.php`, the PO policy, `config/mms_access.php`, `config/mms.php`, `routes/web.php`, `app/Support/NextStepRule.php`, `tests/Unit/NextStepRuleTest.php`, `resources/js/pages/purchase-orders/show.tsx`, `resources/js/components/page-tabs.tsx`, `resources/js/components/purchase-orders/next-step-banner.tsx`, the latest migration of the DV step (as a pattern), `resources/js/pages/exceptions/cancellations/index.tsx`.

**Prompt**
```
Step 8.1a of the MMS project: Flow A, the request, the verification, the approval gate. Read CONTEXT.md decisions 12 and 17 and PHASE-8-PLAN.md sections 3, 4 (T1 to T5) and 5 first.
GOAL: on a VERIFIED, open PO, a person with cancel.initiate records an end-user request for a Notice of Termination, verifies it, sends it for approval, and a person with cancel.finalize records the approving authority's decision. Approved -> PO "For termination"; disapproved or withdrawn -> back to Verified. Nothing about Legal, the Notice or the final Cancelled/Terminated yet (8.1b).
DO, in this order (read the files first, show me the migration, rules and routes, WAIT for my OK):
1. Migration `termination_requests` (PHASE-8-PLAN T1 to T5: purchase_order_id restrict, origin manual|delay, proposed kind, requested_by user, requester name and office, requested_on, reason, report/support note, verified_by/on/note, sent_for_approval_by/at, authority (HOPE, MMS Head, MCC, other text), decision approved|disapproved, decided_on, decision_reference, decision_note, decided_by, plus the nullable columns 8.1b will fill: legal_requested_at/by, notice_received_on, finalized_by/at, outcome cancelled|terminated). The stage is DERIVED from the dates, never stored. One OPEN request per PO (service rule and a test).
2. App\Support\TerminationRule (who may do what at which stage: raise, verify, send for approval, withdraw, decide) used by the Policy and the Service. canDecide() is the ONE place to change if an approval permission is added later. Every PO status change through StatusTransition::apply() with the required reason, audited.
3. Model, Repository, Service (transactions, PO row locked first), Policy, Form Requests, routes as PO page actions.
4. PO page: a "Termination" tab (shown when the person holds cancel.* or a request exists; read-only history for po.view) with the request, its stage and the buttons the person may use. Dialogs for reasons (like the DV return dialog). The PO page header shows the termination status clearly.
5. NextStepRule: NextStepRule::resolve() has cases only for draft, uploaded, escalated and verified (for_termination_approval and for_termination return null today): add the new steps to the `verified` case (verify and send for approval, for cancel.initiate) and add cases for for_termination_approval (record the decision for cancel.finalize; waiting text for others), with facts from the controller that already builds the page, and tests in NextStepRuleTest. Do not add a permission for it.
6. Tests (prefix term_): a case per transition, one open request only, disapproval and withdrawal return to Verified with a reason, a person without the permission is refused, a closed or non-verified PO is refused, audit rows written. Say which existing tests could change BEFORE building; rerun PO, NextStep and Dashboard tests.
7. No email, no Legal button, no deliveries lock, no dashboard widget (8.1b). Keep it provisional in config (termination.provisional).
Give paste blocks as in the project rules.
```
**Done when:** a request can go from "received" through "verified" and "sent for approval" to approved ("For termination") or disapproved (back to Verified with a reason), with the history visible on the PO page.

---

### 8.1b Legal, the Notice, Cancelled/Terminated, closing, delivery block, dashboard

**Status: DONE 2026-12-13** (TerminationLegalTest 17 passed; filtered run 453 passed; browser check by the user: working; CONTEXT.md decision 69). It needed ONE small migration after all: `po_documents.termination_request_id`, so termination files stay out of the PO Bundle and the combined PDF. It also added `dv.payable_po_statuses` (M13, provisional).
**Dependencies:** 8.1a.

**Attach:** the 8.1a files (updated), plus `app/Services/DeliveryService.php`, the delivery policy and rules (`DeliveryDocumentRule`, `DeliveryItemRule`, and whichever rule decides that a PO accepts deliveries), the documents service and the document-type config (Phase 4), `DashboardService.php`, `DashboardRepository.php`, `dashboard-types.ts`, `dashboard-widgets.tsx`, `config/dashboard.php`, `tests/Feature/DashboardTest.php`, `resources/js/pages/exceptions/cancellations/index.tsx`.

**Prompt**
```
Step 8.1b of the MMS project: finish Flow A. Read decisions 17, 29, 37 and 48 of CONTEXT.md and PHASE-8-PLAN.md T2, T5 to T7 first. 8.1a is built.
GOAL: after approval ("For termination"), MMS sends the request to Legal, uploads the Notice of Termination and finalizes Cancelled or Terminated. The PO stops accepting deliveries and closes correctly.
DO, in this order (read first, show me the plan, WAIT):
1. "Send to Legal" button (cancel.initiate): fires the event NoticeToTerminateRequested, stores legal_requested_at/by. No email.
2. Upload of the Notice of Termination and supporting documents with the Phase 4 documents service. The document types notice_of_termination and supporting_document already exist; make the stage `exception` selectable on the Termination tab only (add `exception` to the stages of supporting_document). Say how the PO Bundle merge treats them (they must NOT be merged into the consolidated PDF unless an existing rule says so).
3. Finalize (cancel.finalize): choose Cancelled or Terminated with a reason; the Notice must be uploaded first. StatusTransition, audit.
4. PoClosingRule already closes a cancelled or terminated PO (it counts them as ended early): do NOT change the rule. Call PoClosingRule::sync() (through PurchaseOrderService::syncClosed()) in the transaction that finalizes, with the PO locked, and prove with tests: nothing delivered -> closes at once; delivered and unpaid -> stays open until the DV is paid.
5. Deliveries are already refused from for_termination_approval on (DeliveryRule::PO_STATUSES = [Verified], read by DeliveryItemRule). Do not add a rule. Add a test for each termination status and make sure the Termination tab and the Deliveries page explain WHY (the existing block message names the PO status).
6. The Cancellations page /exceptions/cancellations (replace the plain route with controller, service, repository; section cancellations): requests by stage, filters, link to the PO.
7. Dashboard: fill the placeholder "Termination requests" (delete `termination_queue` from config/dashboard.php; repository method, service key null without the section, type, component, DashboardTest) and add the 9.1d pieces: a whatsNew kind "termination" behind section cancellations plus a test, and the NavBadgeService key `cancellations` only if the sidebar item uses it (say what you chose).
8. NextStepRule steps for send to Legal, upload the Notice, finalize; waiting texts; tests.
9. Tests (prefix term_): Legal event fired once, Notice required before finalize, delivery blocked after approval, closing rules, the page and the widget gated by section. Say which existing tests could change BEFORE building; rerun the Delivery*, Dashboard*, NextStep* tests.
Give paste blocks as in the project rules.
```
**Done when:** a PO goes request -> approval -> Legal -> Notice uploaded -> Cancelled/Terminated, refuses new deliveries after approval, closes at the right time, and shows on the Cancellations page and the dashboard widget.

---

### 8.3b Auto-close after the grace period and the Head of MMS reopen

**Status: DONE 2026-12-14** (`DelayLockTest` 22 passed; full run 816 passed with 4 unrelated failures; browser check by the user: working; CONTEXT.md decision 70). One migration (`2026_12_14_090000_create_po_access_reopens_table`), ONE new permission (`po.reopen`, 42 -> 43). Deviations from the prompt below: the lock banner on the PO page is red for everyone (the plan said grey for others), with the Reopen button only for `po.reopen` holders; the Delays list also shows a "Reopened" pill while a reopen counts; the lock helper is `DeliveryRule::graceLockReason()` plus `isLocked()`/`reopenBlockReason()` and is also read by `DeliveryItemRule`; `tests/TestCase.php` now turns the lock off for every test (older helpers use old fixed dates) and `DelayLockTest` turns it on; reopening does not hide the "Past grace" badge and does not start a new grace period. PROVISIONAL: reopen length 7 days (M8).
**Dependencies:** 8.3a (the timing function and the grace value). 8.1b is helpful but not required.

**Attach:** CONTEXT.md, PROGRESS.md, this plan, final flowchart (Part 1 and Flow C); `PoTiming` (from 8.3a), `app/Support/DeliveryRule.php`, `app/Support/DeliveryItemRule.php`, the delivery and item policies and services, `config/mms_access.php`, `config/mms.php`, `routes/web.php`, `PurchaseOrderController.php`, `NextStepRule.php`, `purchase-orders/show.tsx`, the Delays page (from 8.3a), `DashboardService.php` (overdue widget), `RolePermissionSeeder`.

**Prompt**
```
Step 8.3b of the MMS project: Flow C, access auto-closes after the grace period unless the Head of MMS reopens it. Read PHASE-8-PLAN.md C1 to C3, M8 and M14 first. 8.3a and 8.1b are built.
GOAL: a PO that is past its grace period and not fully delivered refuses new deliveries and delivered-quantity updates, and the MMS Head can reopen it with a written reason.
DO, in this order (read first, ask me anything unclear about what "access" locks, show the plan, WAIT):
1. Migration `po_access_reopens` (purchase_order_id, reopened_by, reason, reopened_on, valid_until, rule_provisional). History is kept; the lock is DERIVED: past grace AND not fully delivered AND no reopen with valid_until >= today AND mms.delivery.lock_after_grace is true. Audit event name `po_access_reopened` (the name `po_reopened` is already used for "closed_at cleared").
2. New permission `po.reopen`: add to config/mms_access.php (permissions list, MMS Head role, section `delays`), run the seeder commands, and tell me the exact PowerShell lines. Update mms:access-matrix expectations and tests that count permissions.
3. Add ONE helper to App\Support\DeliveryRule (for example graceLockReason(PurchaseOrder)) and use it from DeliveryRule::poBlockReason() and DeliveryItemRule::commonBlockReason(), so the policy AND the service stay in sync. Already delivered quantities, documents, property papers, DV and payment must NOT be blocked. The refusal message tells the user to ask the Head of MMS.
4. Reopen action (po.reopen) on the PO page and on the Delays page with a reason dialog; audited. Banner on the PO page: locked (grey for others, with the Reopen step for the Head); a "Locked" badge on the Delays list.
5. NextStepRule: the reopen step for po.reopen holders and the waiting text for the Encoder and PO Reviewer; tests.
6. Dashboard: the overdue widget row says "Locked" where it applies (no new widget). Say if DashboardTest changes.
7. Tests (prefix delay_): the lock turns on after the grace, an extension or a reopen turns it off, the switch config turns the lock off, the payment path still works on a locked PO, a user without po.reopen is refused.
Give paste blocks as in the project rules.
```
**Done when:** a PO past grace refuses a new delivery with a clear message, the MMS Head reopens it and the delivery goes through, and the payment of earlier deliveries is never blocked.

---

### 8.3c "Request Notice to Terminate" (Flow C starts Flow A)

**Status: DONE 2026-12-14** (CONTEXT.md decision 71). No migration, no permission (uses `delay.request-termination`).
**Dependencies:** 8.1a, 8.1b, 8.3a (8.3b is helpful, not required).

**Attach:** the 8.1a and 8.1b service, rule and policy files, `PoTiming`, the Delays page files, `NextStepRule.php`, `purchase-orders/show.tsx`, `config/mms.php`.

**Prompt**
```
Step 8.3c of the MMS project: the button "Request Notice to Terminate" on overdue POs. Read PHASE-8-PLAN.md C6, M5 and T5 first.
GOAL: a person with delay.request-termination can start a termination request (origin `delay`, proposed kind Terminated, reason pre-filled with the days late) on a PO that is past the grace period. It then follows the SAME chain as Flow A (config termination.delay_needs_approval; if that is false the approval stage is skipped by TerminationRule only).
DO: the action on the Delays list and the PO page (dialog with a reason), TerminationRule and service changes, the NextStepRule step, tests (prefix delay_ and term_): refused before the grace period ends, refused for a PO that already has an open request, the request appears on the Cancellations page and the termination widget, the switch config changes the stages. Show the plan and WAIT before coding. No migration, no permission.
Give paste blocks as in the project rules.
```
**Done when:** an overdue PO past grace can be sent into Flow A from the Delays page and ends in Terminated with its Notice attached.

---

### 8.2a Replacement request: items, status, advance notice

**Status: DONE 2026-12-15** (CONTEXT.md decision 72). THREE migrations (`replacement_requests`, `replacement_items`, and `po_documents.replacement_request_id` instead of the single `advance_notice_document id` column, so a wrong letter can be voided and uploaded again), no permission. Added beyond the plan: Withdraw. Voiding a delivery with an open replacement is not blocked (the tab warns).
**Dependencies:** delivered lines (6.1), documents service, statuses.

**Attach:** CONTEXT.md, PROGRESS.md, this plan, final flowchart and briefing (Flow B, slides 14 and 19); `app/Enums/ReplacementStatus.php`, `StatusTransition.php`, `Audit.php`, `DeliveryItem` model and `DeliveryItemService.php`, `DeliveryTotals.php`, the documents service and document-type config (the Advance Notice Letter type), `config/mms_access.php`, `routes/web.php`, `PurchaseOrderController.php`, `NextStepRule.php`, `purchase-orders/show.tsx`, `exceptions/replacements/index.tsx`.

**Prompt**
```
Step 8.2a of the MMS project: Flow B, the replacement request. Read PHASE-8-PLAN.md R1 to R5 and M10, M11 first.
GOAL: a person with replacement.initiate records that delivered items must be replaced: the supplier was contacted, the PO and delivered lines and quantities are selected, each line is "For replacement", the advance notice is requested (event only) and the Advance Notice Letter from OMCC is uploaded.
DO, in this order (read first, show me the migrations and rules, WAIT):
1. Migrations `replacement_requests` (purchase_order_id, reason, supplier_contacted_on and note, advance_notice_requested_at/by, advance_notice_document id, plus the nullable columns 8.2b fills: pull_out_completed_at/by and its fields, supplier_retrieved_on, received_on, remarks) and `replacement_items` (request id, delivery_item_id, quantity, remarks, status = ReplacementStatus, replaced_on). Stages are DERIVED from the dates.
2. App\Support\ReplacementRule (PO verified or later with delivered lines, not closed unless replacement.allow_after_closed; quantity cannot exceed the delivered quantity minus quantities already under replacement), Model, Repository, Service (PO row locked first), Policy, Form Requests, routes as PO page actions.
3. PO page "Replacements" tab: create (select lines and quantities), the contact note, "Request advance notice" (replacement.notify: fires a ReplacementNoticeRequested event like PoVerified, stores the date, no email) and the upload of the Advance Notice Letter with the Phase 4 service (give the existing type advance_notice_letter the stages ['delivery', 'exception']; the delivery use stays).
4. R3: delivered totals and payment are NOT changed. Prove it with a test.
5. NextStepRule steps and tests. Tests (prefix repl_). Say which existing tests could change BEFORE building.
6. Leave the re-inspection as a disabled, clearly marked placeholder (replacement.reinspection_required false). Provisional config replacement.provisional.
Give paste blocks as in the project rules.
```
**Done when:** a replacement request with selected lines can be created, marked "For replacement", the notice requested and the letter uploaded, with the delivered totals unchanged.

---

### 8.2b Pull-Out Form, retrieved, received, list and dashboard

**Status: DONE 2026-12-15** (full run 859 passed, 3 skipped; browser check by the user: working; CONTEXT.md decision 73). It did NOT wait for the sample: MMS has no Pull-Out Form (M12), so a PROVISIONAL one-page form was built (`PullOutForm.php`, config `replacement.print.*`, switch `MMS_REPLACEMENT_PULL_OUT_REQUIRED`). No migration. R6 was built as a waivable payment-review check (`open_replacements`). The print route is named `print-pull-out` (a `print` name clashed with a Wayfinder form helper). Added the same day: a count on the PO page Replacements tab and a replacement note in the "Waiting for the rest of the order" banner.
**Dependencies:** 8.2a.

**Attach:** the 8.2a files (updated), the Pull-Out Form sample, the print files of 6.3 and 7.2b (`PropertyPrintTest`, the print views and `config/mms.php` `property.print.*` as the pattern), `DashboardService.php`, `DashboardRepository.php`, `dashboard-types.ts`, `dashboard-widgets.tsx`, `config/dashboard.php`, `DashboardTest.php`, `NavBadgeService.php`, `DashboardWhatsNewTest.php`, `exceptions/replacements/index.tsx`.

**Prompt**
```
Step 8.2b of the MMS project: finish Flow B. Read PHASE-8-PLAN.md R2, R5, R6 and M12 first. 8.2a is built. I attach the sample of the Pull-Out Form.
GOAL: complete and print the Pull-Out Form, record that the supplier retrieved the item, record the replacement received with remarks and dates, and see all open replacements in a list and on the dashboard.
DO, in this order (read first, show me the plan, WAIT):
1. The Pull-Out Form (replacement.pullout-form): a form with the fields of the sample, a print page and PDF like the property papers of 6.3 (dompdf, config replacement.print.* with the fixed text and names), a button to print, and an upload of the signed copy (document type stage `exception`).
2. "Supplier retrieved" (date) and "Replacement received" (replacement.receive: date, remarks, the optional re-inspection note of R5) which moves the items for_replacement -> replaced through StatusTransition; the request is complete when all its items are replaced.
3. The Replacements page /exceptions/replacements (controller, service, repository; section replacements): open requests by stage, filters, link to the PO.
4. Dashboard: fill the placeholder "Open replacement requests" (delete `open_replacements` from config/dashboard.php; repository method, service key null without the section, type, component, DashboardTest). 9.1d pieces: a whatsNew kind "replacement" behind section replacements with a test, and the NavBadgeService key `replacements` (say what you chose).
5. NextStepRule steps for the form, retrieved, received; tests.
6. ASK ME before touching Phase 7: R6 (an open replacement as a waivable check in the payment review readiness checks). Do not build it unless I say yes.
7. Tests (prefix repl_): print page for permitted users only, the date rules (retrieved after the notice, received after retrieved), items become replaced, delivered totals still unchanged, the widget and list gated by section. Say which existing tests could change BEFORE building.
Give paste blocks as in the project rules.
```
**Done when:** an item goes For replacement -> notice -> Pull-Out Form printed -> retrieved -> Replaced, and the open list and dashboard update.

---

### 8.4 Join-up and clean-up

**Status: not started.** Small; no migration, no permission.
**Dependencies:** 8.1b, 8.2b, 8.3c.

**Prompt (short)**
```
Step 8.4 of the MMS project: join-up of Phase 8. Read PHASE-8-PLAN.md section 4 (all of it) and the "Not built" lists of 8.1 to 8.3 in PROGRESS.md first. Show the plan, then WAIT.
DO: (1) the "Low-performing suppliers" widget (PHASE-9-PLAN definition 4) also counts terminated, cancelled and replacement cases per supplier, as the briefing's dashboard slide says, and shows the three counts; keep the provisional marker and the DashboardTest. (2) PO list badge: show Cancelled and Terminated clearly, and the "Termination" and "Replacement" markers for a PO with an open request. (3) config/dashboard.php placeholders must now be an empty list; remove the "Coming with later steps" section from the page only if it is empty (say what you did). (4) The 9.1d rule: every new kind has its whatsNew case, its NavBadge key (or a reason why not) and a test. (5) Regression: run the full php artisan test and list the failures. (6) Check the three sidebar pages under "Exceptions" for responsive look. Give a "Phase 8 checks" list covering Flow A, B and C end to end with the dummy users.
```

---

## 9. Order to follow

1. Send section 6 (M1 to M14) to the MMS Head, Legal and Accounting, and ask for the **Pull-Out Form sample (M12)** now: it is the only thing a step waits for (8.2b).
2. **8.3a** first: no migration, no permission, a result everyone sees (overdue badge, Delays list). It also creates the shared timing function the later steps use.
3. **8.1a, then 8.1b**: Flow A. Deliveries are already refused from the approval step on, and the closing rule already handles cancelled and terminated POs, so 8.1b is mostly the Legal step, the Notice, the finalize action, the page and the widget.
4. **8.3b** (lock and reopen: the only new permission and the only step that blocks users, so it comes after Flow A is stable), then **8.3c** (the button that joins Flow C to Flow A).
5. **8.2a, then 8.2b**: Flow B. It is independent of the others and has the biggest new form, so it can also be moved earlier if MMS needs replacements first.
6. **8.4**, then the "Phase 8 checks".
7. After each step: update PROGRESS.md and CONTEXT.md, run `php artisan test`, tick the box only after the tests pass and you have checked it in the browser. A step that adds a kind of entry also adds its `DashboardWhatsNewTest` case (9.1d rule).
8. Not in Phase 8 (parked): emails and automatic reminders (Phase 11), the 3-day notice, supplier warning emails, offline mode, line-level cancellation, 9.1c pass 3 ("Waiting for you"; it is easier once all steps exist) and export (9.2).

---

## 10. Text to add after 8.0 (planning only)

**PROGRESS.md.** In the header add: "Step 8.0 (Phase 8 plan) DONE 2026-12-10: PHASE-8-PLAN.md written, nothing built. Next: 8.3a." Change the Phase 8 heading to "Phase 8: Exception flows (plan: PHASE-8-PLAN.md)" and the list to: `[x] 8.0 Plan`, `[ ] 8.3a Delay indicator, Delays list, grace value`, `[ ] 8.1a Termination request: verify, send for approval, decision`, `[ ] 8.1b Legal, Notice, Cancelled/Terminated, closing, delivery block, dashboard`, `[ ] 8.3b Auto-close after grace, Head of MMS reopen (new permission po.reopen)`, `[ ] 8.3c Request Notice to Terminate (Flow C starts Flow A)`, `[ ] 8.2a Replacement request, advance notice`, `[ ] 8.2b Pull-Out Form, retrieved, received, list, dashboard`, `[ ] 8.4 Join-up and clean-up`. Under Open questions add: "2026-12-10 (Phase 8, ask MMS): M1 to M14 of PHASE-8-PLAN.md; first the Pull-Out Form sample (M12), needed before 8.2b."

**CONTEXT.md.** Under "Assumptions to confirm" add one bullet: "Phase 8 (2026-12-10, planning only): built on PROVISIONAL defaults T1 to T7, C1 to C6 and R1 to R6 of PHASE-8-PLAN.md: one termination request table with a derived stage; MMS records the approving authority's decision (no approval permission); Cancelled = withdrawn, Terminated = supplier default; whole PO only; new deliveries blocked from For termination; grace period fixed at 7 days with a lock after it and a reopen by the MMS Head (new permission `po.reopen`, valid 7 days); an overdue termination goes through the same approval; replacement requests do not change delivered totals or payment and have a disabled re-inspection placeholder."
Decision numbers 67 onward are taken by the steps as they are built.