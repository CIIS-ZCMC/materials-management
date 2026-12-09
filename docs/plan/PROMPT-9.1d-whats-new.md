# Prompt and attachments: "What's new", step 9.1d (dashboard feed, highlights, sidebar badges)

Where this belongs: Phase 9, right after step 9.1c pass 3. Planned 2026-12-09. NOT built.

**DO NOT START until 9.1c pass 3 is built and its tests pass.** Pass 3 edits the same dashboard files (DashboardService,
DashboardRepository, dashboard-types.ts, dashboard-widgets.tsx, dashboard.tsx, config/dashboard.php, DashboardTest). Building
both at once means merge conflicts and duplicate cards. Attach the files AFTER pass 3 (the versions that contain "Waiting for you").

## What 9.1d is (and is not)

- 9.1c pass 3 "Waiting for you" answers: *what needs MY ACTION?*
- 9.1d "What's new" answers: *what JUST APPEARED, and where do I click to see it?*
- It only READS existing data. No migration, no new permission, no new route that is not a plain page, no library, no scheduler.
- Same rule as 9.1: **the service is the gate.** A part the user may not see is `null` and its data is never read.
  React does not check permissions.

## DECISIONS (recommended defaults, change here before pasting if you disagree)

| # | Decision | Default |
|---|---|---|
| 1 | Events that count as "new" | PO added; delivery recorded (not voided); DV returned by Finance; property line that needs a decision. "PO verified" only if it can be read cheaply (see the prompt); otherwise skipped and reported |
| 2 | "New" since when | Fixed window, last 48 hours, `config/dashboard.php` key `recent_hours` (48). No stored "last seen" timestamp, no migration. "Since last visit" is a possible later step |
| 3 | Who sees what | Same gates as the 9.1 widgets: PO added and delivery recorded = `po.view`; DV returned = section `dv-finance`; property line = section `property-documents`. No new permission |
| 4 | Where each item links | PO added -> PO page; delivery recorded -> Deliveries page (or the PO page `?tab=deliveries` if that is how pass 1 links it); DV returned -> DV page; property line -> property line page |
| 5 | Shape | BOTH: a feed card "What's new" (latest 8 to 10 events) AND a "+N new" pill on the existing stat cards that links to the filtered list |
| 6 | Sidebar badges | YES, small count on Purchase Orders, Deliveries, Property Documents, DV and Finance. Only for sections the user can access. Cheap grouped counts, cached per user for 60 seconds |
| 7 | Overlap with "Waiting for you" | A feed item that also matches a `NextStepRule` step gets a green "needs your action" dot. It is not repeated as a second card. The feed never repeats the numbers of the existing widgets, it links to the same pages |

## ATTACH. Use the latest versions from your project (the ones AFTER pass 3).

Always:
- CONTEXT.md, PROGRESS.md, PHASE-9-PLAN.md

Dashboard (these all changed in pass 3, send the new versions):
- app/Services/DashboardService.php, app/Repositories/DashboardRepository.php (and its interface if there is one)
- app/Http/Controllers/DashboardController.php
- resources/js/pages/dashboard.tsx
- resources/js/components/dashboard/dashboard-widgets.tsx, widget-card.tsx, dashboard-types.ts
- config/dashboard.php
- tests/Feature/DashboardTest.php

Needed to link and to mark "needs your action":
- app/Support/NextStepRule.php (read only, do not change it)
- routes/web.php
- config/mms_access.php

Sidebar badges:
- resources/js/components/app-sidebar.tsx
- resources/js/components/nav-main.tsx
- resources/js/hooks/use-access.ts (or .tsx)
- app/Http/Middleware/HandleInertiaRequests.php
- resources/js/types (the file that defines the shared Inertia props and `NavItem`)

Data sources, only if the session asks for them:
- the models and migrations of `purchase_orders`, `deliveries`, `disbursement_vouchers`, `delivery_items`, `property_decisions`
- the audit log model, if "PO verified" is going to be read from it

Tip: if attachments are limited, send the "always" files, the Dashboard group and routes/web.php first. Do the dashboard
part (prompt part A) in one session and the sidebar badges (part B) in a second one.

## PROMPT PART A (paste this): feed card and "+N new" pills

```
Step 9.1d part A of the MMS project: the dashboard card "What's new" and "+N new" pills on the stat cards. Read CONTEXT.md decisions 63 and 65
and PHASE-9-PLAN.md first. 9.1c pass 3 is built and its tests pass (DashboardTest and NextStepTest).

GOAL: a user who opens the dashboard sees, without hunting, what appeared in the last 48 hours in the sections they may use (a new PO, a new
delivery, a DV returned by Finance, a property line that needs a decision), and can click an item to go straight to it.

DECISIONS (already made, do not reopen):
- Window: config/dashboard.php `recent_hours` => 48. Nothing stored, no "last seen", no migration.
- Events and gates: PO added and delivery recorded (deliveries not voided) need po.view; DV returned needs section `dv-finance`; property line
  needing a decision needs section `property-documents`. "PO verified": include it ONLY if it can be read with one cheap query from data that
  already exists (a status change date or the audit log); if not, skip it and tell me why.
- The service is the gate: DashboardService returns null for a part the user may not see and its repository method is never called.
- Feed: the latest 10 events, newest first, MIXED across kinds (merge in PHP from at most 10 rows per kind, one query per kind, never a query
  per row). Each item: kind, short text (for example "PO 2026-0123 added", "Delivery recorded for PO 2026-0123"), who/what if cheap, time ago,
  link. Keep the text short and in plain words.
- Pills: the stat cards Open POs and Deliveries today (and Property documents pending when it makes sense) get a small "+N new" pill that links
  to the matching list. If the list has no filter for "new", link to the list sorted newest first; do NOT add a new filter unless it is trivial
  and tested.
- Overlap: when a feed item also matches a NextStepRule step for THIS user, mark it "needs your action" (green dot). Reuse the counting or
  facts that pass 3 already has; do not copy the rule, and do not repeat the numbers of "Waiting for you" or of the existing widgets.
- Empty state: if nothing is new, show one calm line ("Nothing new in the last 48 hours"), not an empty card. A user with no gated part gets null.

DO, in this order (stop and tell me if a file I attached is missing):
1. Tell me which existing DashboardTest tests could change BEFORE building.
2. Config: add `recent_hours` and `feed_rows` (10) to config/dashboard.php (do not touch "placeholders").
3. DashboardRepository: one method per event kind (limit and cutoff passed in), returning plain arrays with ids, a date and the data for the text.
4. DashboardService: a private method `whatsNew()` and the key `whats_new` in build() (null when the user may see no kind), plus the `new_counts`
   used by the pills (counts only, one grouped query per kind).
5. Types and components: `WhatsNewWidget` in dashboard-widgets.tsx, types in dashboard-types.ts, the pill in widget-card.tsx or in the
   dashboard.tsx stat cards. Use existing components, responsive, no new library. Links with the generated route helpers (Wayfinder), not
   hard-coded strings, unless a helper does not exist yet (then say so).
6. Tests in DashboardTest: one test per kind (an event inside the window shows, an event outside it does not), one test that a user without
   the permission gets null and that the repository is not asked for that kind, one test for the "needs your action" mark, one for the pills.
7. Re-run DashboardTest, NextStepTest and NextStepRuleTest and say which passed.
8. Keep the rules of the project: server decides and React draws; no new permission, no migration, no new route, no new library; Policies and
   Rules stay the real protection. Do NOT rewrite PROGRESS.md, CONTEXT.md or PHASE-9-PLAN.md.

Give me: the files to copy, the files to edit by hand (with the exact edit), php -l result for every PHP file touched, and paste blocks: a
PROGRESS summary line for 9.1d part A, a "Step 9.1d part A checks" list, a short addition to CONTEXT.md (next free decision number), and the
PHASE-9-PLAN.md line for the "What's new" widget row.
```

## PROMPT PART B (separate session, after part A): sidebar badges

```
Step 9.1d part B of the MMS project: small "new" count badges on the sidebar items. Read CONTEXT.md and PHASE-9-PLAN.md (9.1d) first. Part A is
built; reuse its window (config/dashboard.php `recent_hours`) and, where possible, its repository count methods so the sidebar, the pills and the
feed never disagree.

GOAL: from ANY page, the user sees a small count on Purchase Orders, Deliveries, Property Documents and DV and Finance when something new appeared
in the last 48 hours, and only for sections they may open.

DECISIONS (already made, do not reopen):
- Counts are shared through HandleInertiaRequests as ONE lazy closure prop (for example `nav_badges`), evaluated only for an authenticated user
  and only for the sections that user passes canAccess() for. A section the user cannot open has no key and its count is never queried.
- Cheap: one grouped count per section, cached per user for 60 seconds (Cache::remember with a key that includes the user id). If caching is
  already used differently in the project, follow that and tell me.
- Use the SAME definition of "new" as part A. Counts of events that need no permission beyond the section gate only.
- Frontend: app-sidebar.tsx gets an optional `badge` per item (read from the shared prop by section), nav-main.tsx draws it as a small pill, and
  it must also look right when the sidebar is collapsed to icons (a small dot or number on the icon) and on mobile. Cap the number at "99+".
- No new permission, no migration, no new route, no library. Do not change the access rule of any page.

DO, in this order (stop and tell me if a file I attached is missing):
1. Tell me which existing tests could change BEFORE building (for example tests that assert the exact shared Inertia props).
2. Backend: the service or support class that builds the counts, the closure in HandleInertiaRequests, the cache.
3. Frontend: shared prop type, `badge` support in app-sidebar.tsx and nav-main.tsx, collapsed and mobile look.
4. Tests: a feature test that a user with only `po.view` gets only the PO and delivery keys, one that a user with no section gets none, one that
   the counts agree with the dashboard pills for the same seeded data.
5. Re-run DashboardTest and the tests that assert Inertia props, and say which passed.
6. Do NOT rewrite PROGRESS.md or CONTEXT.md.

Give me: files to copy, files to edit by hand (exact edit), php -l result, and paste blocks: PROGRESS summary line for 9.1d part B, a "Step 9.1d part B
checks" list, and a short addition to CONTEXT.md.
```

## Not built in 9.1d (possible later)

- "New since my last visit" (needs a stored per-user timestamp, so a migration; decide with the office first).
- Per-user choice of which events to show, mark-as-read, e-mail or push notifications.
- Auto-refresh or live updates of the badges (they refresh on each page visit and after 60 seconds of cache).
- Dashboard date-range filter and export (Phase 9.2).
