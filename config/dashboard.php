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
| placeholders        cards for widgets whose step is NOT built yet. When a step builds its widget, DELETE its entry
|                     here and add the real widget in DashboardService + dashboard-widgets.tsx.
|                     "section" is the menu section whose users will see the card (Gate "section.<name>").
*/

return [

    'top_rows' => 8,

    'transaction_days' => 14,

    'supplier_min_pos' => 3,

    'supplier_top' => 5,

    'placeholders' => [
        [
            'key' => 'pending_dvs',
            'title' => 'Pending DVs',
            'description' => 'Disbursement vouchers still being prepared or waiting to be forwarded to Finance.',
            'step' => '7.2',
            'section' => 'dv-finance',
        ],
        [
            'key' => 'dv_status',
            'title' => 'DV processing status',
            'description' => 'How many DVs are in each status: draft, for Finance, received, disbursed, returned.',
            'step' => '7.3',
            'section' => 'dv-finance',
        ],
        [
            'key' => 'po_dv_summary',
            'title' => 'PO and DV summary',
            'description' => 'One overall view of POs and their DVs, from delivery to payment.',
            'step' => '7.3',
            'section' => 'dv-finance',
        ],
        [
            'key' => 'finance_returns',
            'title' => 'Pending Finance returns',
            'description' => 'Transactions Finance sent back with remarks and not yet fixed.',
            'step' => '7.3',
            'section' => 'dv-finance',
        ],
        [
            'key' => 'open_replacements',
            'title' => 'Open replacement requests',
            'description' => 'Items marked For Replacement that are not yet received back from the supplier.',
            'step' => '8.2',
            'section' => 'replacements',
        ],
        [
            'key' => 'termination_queue',
            'title' => 'Termination requests',
            'description' => 'POs waiting for approval or for the Notice of Termination (Flow A).',
            'step' => '8.1',
            'section' => 'cancellations',
        ],
    ],

];
