// The shape DashboardService::build() sends (step 9.1). A widget the user may not see is null.

export type CountItem = { value: string; label: string; count: number };

export type OverdueRow = {
    id: number;
    po_number: string;
    supplier: string;
    due_date: string | null;
    days_late: number;
    past_grace: boolean;
    locked: boolean; // step 8.3b: past grace and no reopen counting
    progress: string;
};

export type SupplierRow = {
    supplier_id: number;
    name: string;
    overdue: number;
    verified: number;
    share: number;
};

export type FinanceReturnRow = {
    id: number;
    number: string;
    po_number: string | null;
    purchase_order_id: number;
    payee: string | null;
    returned_on: string | null;
    days_waiting: number;
    reason: string;
};

export type PipelineCell = { count: number; amount: string };

// Step 9.1d. One entry of the "What's new" card; `href` is null when the person may not open the record.
export type WhatsNewKind = 'po_added' | 'delivery_recorded' | 'dv_returned' | 'property_line' | 'termination' | 'replacement' | 'po_returned';

export type WhatsNewItem = {
    key: string;
    kind: WhatsNewKind;
    title: string;
    detail: string | null;
    ago: string;
    href: string | null;
};

// Step 8.1b: one open termination request on the dashboard.
export type TerminationQueueRow = {
    id: number;
    po_id: number;
    po_number: string;
    supplier: string;
    stage: 'preparing' | 'for_approval' | 'approved' | 'with_legal';
    stage_label: string;
    requested_on: string | null;
};

// Step 8.2b: one open replacement request on the dashboard.
export type ReplacementQueueRow = {
    id: number;
    po_id: number;
    po_number: string;
    supplier: string;
    stage: 'open' | 'notice_requested' | 'pull_out' | 'retrieved';
    stage_label: string;
    contacted_on: string | null;
};

export type PlaceholderCard = {
    key: string;
    title: string;
    description: string;
    step: string;
};

export type DashboardWidgets = {
    as_of: string;
    po_status: {
        statuses: CountItem[];
        open_total: number;
        closed_total: number;
        verified_progress: CountItem[];
    } | null;
    overdue: {
        total: number;
        past_grace: number;
        grace_days: number | null;
        // Step 8.3a: true while MMS has not confirmed the grace value (config mms.delivery.grace_provisional).
        grace_provisional: boolean;
        can_open: boolean;
        rows: OverdueRow[];
    } | null;
    transactions: {
        total: number;
        today: number;
        days: { date: string; label: string; count: number }[];
    } | null;
    suppliers: {
        min_pos: number;
        rows: SupplierRow[];
    } | null;
    property: {
        pending_decision: number;
        pending_documents: number;
        provisional: boolean;
    } | null;
    pending_dvs: {
        draft: number;
        ready_to_send: number;
        for_finance: number;
    } | null;
    // Step 7.3b (section dv-finance). `can_open` = the person may read DVs, so the links are drawn only then.
    dv_status: {
        statuses: CountItem[];
        active_total: number;
        can_open: boolean;
    } | null;
    finance_returns: {
        total: number;
        can_open: boolean;
        rows: FinanceReturnRow[];
    } | null;
    payment_age: {
        limit: number;
        warn: number;
        late: number;
        near: number;
        total: number;
        can_open: boolean;
        rows: { id: number; purchase_order_id: number; po_number: string; iar_number: string; received_on: string; days: number; late: boolean }[];
    } | null;
    payment_pipeline: {
        no_dv: PipelineCell;
        on_dv: PipelineCell;
        paid: PipelineCell;
    } | null;
    // Step 8.1b (section cancellations). `can_open` = po.view, so the rows link to the PO only then.
    termination_queue: {
        total: number;
        approval: number;
        to_legal: number;
        with_legal: number;
        can_open: boolean;
        rows: TerminationQueueRow[];
    } | null;
    // Step 8.2b (section replacements). `can_open` = po.view, so the rows link to the PO only then.
    replacement_queue: {
        total: number;
        open: number;
        notice_requested: number;
        pull_out: number;
        retrieved: number;
        can_open: boolean;
        rows: ReplacementQueueRow[];
    } | null;
    // Step 9.1d (null when the person sees none of its kinds). `counts` also feed the "+N new" pills on the stat cards.
    whats_new: {
        hours: number;
        items: WhatsNewItem[];
        counts: {
            pos: number;
            deliveries: number;
            property: number;
            dvs: number;
            terminations: number;
            replacements: number;
            returned: number; // step 4.8a: POs returned to Procurement
            deliveries_can_open: boolean;
        };
    } | null;
    placeholders: PlaceholderCard[];
};