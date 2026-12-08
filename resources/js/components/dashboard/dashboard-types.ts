// The shape DashboardService::build() sends (step 9.1). A widget the user may not see is null.

export type CountItem = { value: string; label: string; count: number };

export type OverdueRow = {
    id: number;
    po_number: string;
    supplier: string;
    due_date: string | null;
    days_late: number;
    past_grace: boolean;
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
    payment_pipeline: {
        no_dv: PipelineCell;
        on_dv: PipelineCell;
        paid: PipelineCell;
    } | null;
    placeholders: PlaceholderCard[];
};
