<?php

/*
|--------------------------------------------------------------------------
| Dashboard (step 9.1, built early while Phase 7 is still in progress)
|--------------------------------------------------------------------------
| NEW file, so it never collides with config/mms.php. Everything here is PROVISIONAL until MMS answers the open
| questions listed in docs/PHASE-9-PLAN.md.
|
| top_rows            how many rows the "Overdue POs" list shows
| transaction_days    days shown in the "Deliveries per day" chart (today included)
| supplier_min_pos    a supplier needs at least this many verified POs before it can be ranked as low-performing
| supplier_top        how many suppliers the ranking shows
| recent_hours        step 9.1d: an entry counts as "new" for this many hours after it appears (no stored "last seen")
| feed_rows           step 9.1d: how many entries the "What's new" card lists
| placeholders        cards for widgets whose step is NOT built yet. When a step builds its widget, DELETE its entry
|                     here and add the real widget in DashboardService + dashboard-widgets.tsx.
|                     (8.2b removed open_replacements: it is the real widget replacement_queue now; 8.1b removed termination_queue; 7.3b removed dv_status, finance_returns and po_dv_summary: they are real widgets now.)
|                     "section" is the menu section whose users will see the card (Gate "section.<name>").
*/

return [

    'top_rows' => 8,

    'transaction_days' => 14,

    'supplier_min_pos' => 3,

    'supplier_top' => 5,

    'recent_hours' => 48,

    'feed_rows' => 10,

    /*
    | 60-day payment monitoring (decision 91): calendar days from a delivery's date received to the payment date of its
    | disbursed DV. A delivery older than payment_warn_days and still unpaid is listed; past payment_limit_days it is late.
    */
    'payment_limit_days' => 60,

    'payment_warn_days' => 45,

    'placeholders' => [],

];