import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, Ban, Pencil } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import type { PoDeliveriesData } from '@/components/deliveries/delivery-types';
import PoDeliveriesPanel from '@/components/deliveries/po-deliveries-panel';
import FlowStrip from '@/components/dv-finance/flow-strip';
import Heading from '@/components/heading';
import PageTabs from '@/components/page-tabs';
import PoPaymentsPanel from '@/components/purchase-orders/po-payments-panel';
import type { PoPaymentsData } from '@/components/purchase-orders/po-payments-panel';
import PoPaymentActions from '@/components/payment-reviews/po-payment-actions';
import type { PoPaymentData } from '@/components/payment-reviews/payment-shared';
import RequestTerminationDialog from '@/components/purchase-orders/request-termination-dialog';
import AccessLockBanner from '@/components/purchase-orders/access-lock-banner';
import type { PoAccess } from '@/components/purchase-orders/access-lock-banner';
import NextStepBanner from '@/components/purchase-orders/next-step-banner';
import type { NextStep } from '@/components/purchase-orders/next-step-banner';
import OverdueBadgeSlot, { type PoTimingBadge } from '@/components/purchase-orders/overdue-badge-slot';
import { buildPoSteps } from '@/components/purchase-orders/po-flow';
import type { PoJourney } from '@/components/purchase-orders/po-flow';
import PoChecklistPanel from '@/components/purchase-orders/po-checklist-panel';
import type { PoChecklistData } from '@/components/purchase-orders/po-checklist-panel';
import PoDocumentsPanel from '@/components/purchase-orders/po-documents-panel';
import type { PoDocumentsData } from '@/components/purchase-orders/po-documents-panel';
import { formatPhp, orDash } from '@/components/purchase-orders/po-format';
import PoHistoryList from '@/components/purchase-orders/po-history-list';
import type { HistoryEntry } from '@/components/purchase-orders/po-history-list';
import PoPrintButton from '@/components/purchase-orders/po-print-button';
import PoReviewActions from '@/components/purchase-orders/po-review-actions';
import PoProgressBadge from '@/components/purchase-orders/po-progress-badge';
import PoSubmitButton from '@/components/purchase-orders/po-submit-button';
import PoTerminationPanel from '@/components/purchase-orders/po-termination-panel';
import type { TerminationData } from '@/components/purchase-orders/po-termination-panel';
import PoReplacementsPanel from '@/components/purchase-orders/po-replacements-panel';
import type { ReplacementsData } from '@/components/purchase-orders/po-replacements-panel';
import RecordExtensionDialog from '@/components/purchase-orders/record-extension-dialog';
import type { ScheduleSplitData } from '@/components/purchase-orders/schedule-split-editor';
import ResponsiveList from '@/components/responsive-list';
import type { ListColumn } from '@/components/responsive-list';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

type ItemRow = {
    id: number;
    description: string;
    category: string;
    unit: string;
    unit_price: string;
    quantity_ordered: number;
    line_total: string;
    in_catalog: boolean;
    stock_no: string | null;
    brand: string | null;
    manufacturer: string | null;
    country_of_origin: string | null;
    specifications: string | null;
};

type ExtensionRow = {
    id: number;
    extra_days: number;
    reason: string;
    old_due_date: string;
    new_due_date: string;
    approved_by: string | null;
    approved_at: string;
};

type PurchaseOrder = {
    id: number;
    po_number: string;
    supplier: string;
    supplier_details: {
        address: string | null;
        tin: string | null;
        contact_no: string | null;
        supply_chain_role: string | null;
    };
    source: string;
    external_id: string | null;
    po_date: string | null;
    emailed_date: string | null;
    delivery_term_days: number | null;
    due_date: string | null;
    // Step 8.3a: overdue / past grace badge next to the due date (App\Support\PoTiming); null = no badge.
    timing: PoTimingBadge | null;
    pr_no: string | null;
    caf_no: string | null;
    mode_of_procurement: string | null;
    remarks: string | null;
    status: { value: string; label: string };
    closed_at: string | null;
    items: ItemRow[];
    total: string;
    schedules: string[];
    schedule_split: ScheduleSplitData | null;
    extensions: ExtensionRow[];
    edit: { allowed: boolean; reason: string | null };
    extension: { allowed: boolean; reason: string | null; max_days: number; counting: string };
    // Step 8.3b: the grace-period lock and the reopen (derived on the server).
    access: PoAccess;
    delay_request: { days_late: number; due_date: string } | null;
    review: { can_verify: boolean; can_escalate: boolean; can_send_back: boolean; reason: string | null; send_back_reason: string | null };
    checklist: PoChecklistData;
    escalation: { reason: string | null; needs: string[]; papers: string[]; by: string | null; at: string } | null;
    history: HistoryEntry[];
    documents: PoDocumentsData;
    deliveries: PoDeliveriesData;
    payment: PoPaymentData;
    // Step 7.3b: the Payments tab (DVs, Finance steps, paid / unpaid per delivery). null = the person may not read DVs: no tab.
    dv_payments: PoPaymentsData | null;
    // Step 8.1a: the Termination tab (Flow A). null = the person holds no cancel.* permission and the PO has no request: no tab.
    termination: TerminationData | null;
    // Step 8.2a: the Replacements tab (Flow B). null = the person holds no replacement.* permission and the PO has no request: no tab.
    replacements: ReplacementsData | null;
    journey: PoJourney;
    // "Your next step" for the person looking at the page (App\Support\NextStepRule), or null when there is nothing for them to do.
    next_step: NextStep | null;
};

type Props = { purchaseOrder: PurchaseOrder };

const TABS = [
    { key: 'details', label: 'Details' },
    { key: 'items', label: 'Items' },
    { key: 'schedule', label: 'Schedule' },
    { key: 'deliveries', label: 'Deliveries' },
    { key: 'documents', label: 'Documents' },
    { key: 'payments', label: 'Payments' },
    { key: 'termination', label: 'Termination' },
    { key: 'replacements', label: 'Replacements' },
    { key: 'history', label: 'History' },
] as const;

type TabKey = (typeof TABS)[number]['key'];

function Field({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div>
            <dt className="text-sm text-muted-foreground">{label}</dt>
            <dd className="mt-0.5 min-w-0 break-words font-medium">{children}</dd>
        </div>
    );
}

// The printed details of a line (brand, manufacturer, country, specifications), as small grey lines
// under the description. Shows nothing when the line has none of them.
function LineDetails({ item }: { item: ItemRow }) {
    const parts = [
        item.brand ? `Brand: ${item.brand}` : null,
        item.manufacturer ? `Manufacturer: ${item.manufacturer}` : null,
        item.country_of_origin ? `Country of origin: ${item.country_of_origin}` : null,
        item.specifications ? `Specifications: ${item.specifications}` : null,
    ].filter((part): part is string => part !== null);

    return (
        <>
            {parts.map((part) => (
                <span key={part} className="block text-xs font-normal text-muted-foreground">
                    {part}
                </span>
            ))}
        </>
    );
}

// Step 3.3c: how many units of each line arrive in each delivery column (what form 04A prints).
// Shown only when the PO uses the split. The first column is "within the delivery term from receipt".
function QuantitySplit({ po }: { po: PurchaseOrder }) {
    const split = po.schedule_split;

    if (!split) {
        return null;
    }

    const hasTermColumn = Object.values(split.term_quantities).some((quantity) => quantity !== null);
    const days = po.delivery_term_days ?? 0;

    return (
        <section className="space-y-2">
            <h3 className="text-base font-medium">Quantity per delivery date</h3>
            <div className="space-y-3">
                {po.items.map((item, index) => {
                    const cells: { label: string; quantity: number }[] = [];

                    if (hasTermColumn) {
                        cells.push({ label: `Within ${days} ${days === 1 ? 'day' : 'days'} from receipt`, quantity: split.term_quantities[String(item.id)] ?? 0 });
                    }

                    for (const column of split.columns) {
                        cells.push({ label: column.date, quantity: column.quantities[String(item.id)] ?? 0 });
                    }

                    const placed = cells.reduce((sum, cell) => sum + cell.quantity, 0);

                    return (
                        <div key={item.id} className="space-y-2 rounded-md border p-3">
                            <div className="flex flex-wrap items-baseline justify-between gap-2">
                                <p className="min-w-0 text-sm font-medium break-words">
                                    Line {index + 1}: {item.description}
                                </p>
                                <p className={`text-sm tabular-nums ${placed === item.quantity_ordered ? 'text-muted-foreground' : 'text-destructive'}`}>
                                    {placed} of {item.quantity_ordered}
                                </p>
                            </div>
                            <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                {cells.map((cell) => (
                                    <div key={cell.label}>
                                        <dt className="text-xs text-muted-foreground">{cell.label}</dt>
                                        <dd className="font-medium tabular-nums">{cell.quantity.toLocaleString('en-US')}</dd>
                                    </div>
                                ))}
                            </dl>
                        </div>
                    );
                })}
            </div>
        </section>
    );
}

const itemColumns: ListColumn<ItemRow>[] = [
    {
        key: 'description',
        header: 'Description',
        card: 'title',
        cell: (i) => (
            <>
                <span className="block">{i.description}</span>
                <LineDetails item={i} />
            </>
        ),
    },
    {
        key: 'catalog',
        header: 'Catalog',
        card: 'summary',
        cell: (i) => (i.in_catalog ? 'In catalog' : <Badge variant="outline">Not in catalog</Badge>),
        cardCell: (i) => (i.in_catalog ? null : <Badge variant="outline">Not in catalog</Badge>),
    },
    { key: 'stock_no', header: 'Stock no.', cell: (i) => orDash(i.stock_no) },
    { key: 'category', header: 'Category', cell: (i) => i.category },
    { key: 'unit', header: 'Unit', cell: (i) => i.unit },
    { key: 'quantity_ordered', header: 'Qty ordered', className: 'tabular-nums', cell: (i) => i.quantity_ordered },
    { key: 'unit_price', header: 'Unit price', className: 'tabular-nums', cell: (i) => formatPhp(i.unit_price) },
    { key: 'line_total', header: 'Line total', card: 'badge', className: 'font-medium tabular-nums', cell: (i) => formatPhp(i.line_total) },
];

// An extension is recorded and approved by the same person in one step, so one column covers both.
const extensionColumns: ListColumn<ExtensionRow>[] = [
    { key: 'extra_days', header: 'Days added', card: 'title', cell: (e) => `+${e.extra_days} ${e.extra_days === 1 ? 'day' : 'days'}` },
    { key: 'reason', header: 'Reason', card: 'summary', cell: (e) => e.reason },
    { key: 'old_due_date', header: 'Old due date', className: 'tabular-nums', cell: (e) => e.old_due_date },
    { key: 'new_due_date', header: 'New due date', className: 'tabular-nums', cell: (e) => e.new_due_date },
    { key: 'approved_by', header: 'Recorded by', cell: (e) => orDash(e.approved_by) },
    { key: 'approved_at', header: 'Recorded on', cell: (e) => e.approved_at },
];

export default function PurchaseOrderShow({ purchaseOrder: po }: Props) {
    // ?tab=documents in the address opens that tab (after "Create PO" Procurement lands on Documents, and the dashboard can link to a tab).
    const { url } = usePage();
    const requestedTab = new URLSearchParams(url.split('?')[1] ?? '').get('tab');

    // React state: which tab is open. Changing it re-draws the page without reloading it.
    // The Payments tab exists only when the server sent its data (the person may read DVs).
    // The Termination tab exists only when the server sent its data (step 8.1a).
    const tabs = TABS.filter((t) => (t.key !== 'payments' || po.dv_payments !== null) && (t.key !== 'termination' || po.termination !== null) && (t.key !== 'replacements' || po.replacements !== null));
    const openTermination = po.termination?.open ?? null;
    const [tab, setTab] = useState<TabKey>(() => (tabs.some((t) => t.key === requestedTab) ? (requestedTab as TabKey) : 'details'));

    // Step 4.8b: a soft reminder in the Submit dialogs. It never blocks.
    const unknown = po.checklist.not_identified.length;
    const checklistNote =
        [
            po.checklist.required_marked < po.checklist.required_total ? `Checklist: ${po.checklist.required_marked} of ${po.checklist.required_total} required papers marked.` : '',
            unknown > 0 ? `${unknown} required ${unknown === 1 ? 'paper is' : 'papers are'} not identified yet.` : '',
        ]
            .filter(Boolean)
            .join(' ') || null;
    const tabLabels = Object.fromEntries(TABS.map((t) => [t.key, t.label]));

    return (
        <>
            <Head title={`PO ${po.po_number}`} />

            <div className="space-y-4 p-4 md:space-y-6">
                <Button asChild variant="outline" size="sm">
                    <Link href="/purchase-orders">
                        <ArrowLeft className="size-4" /> All purchase orders
                    </Link>
                </Button>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Heading title={po.po_number} description={po.supplier} />
                    <div className="flex flex-wrap items-center gap-2">
                        {/* Verify / Send back to Procurement (PO Reviewer) and Submit again (Procurement). The server decides. */}
                        <PoReviewActions poId={po.id} poNumber={po.po_number} dueDate={po.due_date} review={po.review} checklistNote={checklistNote} files={po.documents.rows.filter((row) => row.status === 'active')} blockedPapers={po.checklist.gate ? po.checklist.not_identified : []} paperChoices={po.checklist.items.filter((item) => item.not_identified || item.state === 'missing').map((item) => ({ key: item.key, label: item.label, why: item.state === 'missing' ? `${po.checklist.labels.missing}${item.note ? `: ${item.note}` : ''}` : 'Not identified yet' }))} />
                        {/* Print PO (step 4.6): only a PO made in the system. Opens the PDF in a new tab; nothing is stored. */}
                        <PoPrintButton poId={po.id} source={po.source} />
                        {/* Payment review (step 7.1): the DV Processor starts one; people who may read reviews see the open ones. */}
                        <PoPaymentActions poId={po.id} payment={po.payment} />
                        {po.edit.allowed && (
                            <Button asChild size="sm">
                                <Link href={`/purchase-orders/${po.id}/edit`}>
                                    <Pencil className="size-4" /> Edit
                                </Link>
                            </Button>
                        )}
                        {/* Submit to Reviewer (Procurement): on every tab once the PO has an active document. The server decides (documents.can_submit). */}
                        <PoSubmitButton poId={po.id} canSubmit={po.documents.can_submit} consolidated={po.documents.consolidated} checklistNote={checklistNote} blockedPapers={po.checklist.gate ? po.checklist.not_identified : []} />
                        {/* A verified PO shows how much of it has arrived (derived on the server, never saved). */}
                        <PoProgressBadge status={po.status} progress={po.deliveries.progress} />
                    </div>
                </div>

                {/* How far this PO has got. Delivery opens the Deliveries tab; the review and DV steps link to their pages when the person may open them. */}
                <FlowStrip
                    compact
                    label="Progress of this purchase order"
                    steps={buildPoSteps({
                        status: po.status,
                        journey: po.journey,
                        canOpenPayment: po.payment.can_view,
                        onOpenDeliveries: () => setTab('deliveries'),
                    })}
                />

                {/* Step 8.3b: locked after the grace period (with the Reopen button for the Head of MMS), or the reopen that is counting. */}
                <AccessLockBanner access={po.access} poId={po.id} poNumber={po.po_number} />
                {po.delay_request && (
                    <div>
                        <RequestTerminationDialog poId={po.id} poNumber={po.po_number} daysLate={po.delay_request.days_late} dueDate={po.delay_request.due_date} />
                    </div>
                )}

                {/* What this person should do next (or who has the PO now). The server decides; the target tab gets a dot below. */}
                <NextStepBanner step={po.next_step} currentTab={tab} tabLabels={tabLabels} onOpenTab={(key) => setTab(key as TabKey)} />

                {/* Step 4.8j: the bundle is no longer exactly what the Reviewer verified. */}
                {po.documents.rows.some((row) => row.status === 'active' && row.late_reason) && (
                    <div className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm">
                        <p className="font-medium">A paper was added after verification</p>
                        <ul className="mt-0.5 list-disc pl-5">
                            {po.documents.rows
                                .filter((row) => row.status === 'active' && row.late_reason)
                                .map((row) => (
                                    <li key={row.id} className="break-words">
                                        {row.original_name}: {row.late_reason}
                                    </li>
                                ))}
                        </ul>
                    </div>
                )}

                {/* Why the PO was returned, right where the correction starts. */}
                {po.escalation && (
                    <div className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm">
                        <p className="font-medium">Returned to Procurement</p>
                        <p className="mt-0.5 break-words">{po.escalation.reason ?? 'No reason was recorded.'}</p>
                        {po.escalation.needs.length > 0 && (
                            <p className="mt-0.5">Needs: {po.escalation.needs.map((n) => (n === 'documents' ? 'Documents' : 'PO details')).join(' and ')}</p>
                        )}
                        {po.escalation.papers.length > 0 && (
                            <div className="mt-1">
                                <p className="font-medium">Papers to fix:</p>
                                <ul className="list-disc pl-5">
                                    {po.escalation.papers.map((paper) => (
                                        <li key={paper} className="break-words">{paper}</li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        <p className="mt-1 text-xs text-muted-foreground">
                            {po.escalation.by ?? 'Unknown user'} · {po.escalation.at}
                        </p>
                    </div>
                )}

                {/* Step 8.1a: an open termination request is shown on every tab, with a link to the Termination tab. */}
                {openTermination && (
                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm">
                        <p>
                            <Ban className="mr-1 inline size-4" />
                            <span className="font-medium">Termination request #{openTermination.id}:</span> {openTermination.stage.label}
                            {openTermination.authority ? ` (${openTermination.authority})` : ''}
                        </p>
                        {tab !== 'termination' && (
                            <Button size="sm" variant="outline" onClick={() => setTab('termination')}>
                                Open the Termination tab
                            </Button>
                        )}
                    </div>
                )}

                {po.edit.reason && <p className="text-sm text-muted-foreground">{po.edit.reason}</p>}
                {po.review.reason && <p className="text-sm text-muted-foreground">{po.review.reason}</p>}
                {po.review.send_back_reason && <p className="text-sm text-muted-foreground">{po.review.send_back_reason}</p>}

                {/* Tabs: same underline style as the rest of the app; they wrap on a phone instead of scrolling sideways */}
                <PageTabs wrap label="Purchase order sections" items={tabs.map((t) => ({
                        key: t.key,
                        label: t.label,
                        active: tab === t.key,
                        attention: po.next_step?.tone === 'action' && po.next_step.tab === t.key && tab !== t.key,
                        // Open replacement requests show as a number on the Replacements tab, for everyone who can see the tab.
                        count: t.key === 'replacements' && (po.replacements?.summary.open ?? 0) > 0 ? po.replacements!.summary.open : undefined,
                        onClick: () => setTab(t.key),
                    }))} />

                {tab === 'details' && (
                    <dl className="grid gap-x-8 gap-y-4 sm:grid-cols-2">
                        <Field label="PO number">{po.po_number}</Field>
                        <Field label="Supplier">{po.supplier}</Field>
                        <Field label="Supplier address">{orDash(po.supplier_details.address)}</Field>
                        <Field label="Supplier TIN">{orDash(po.supplier_details.tin)}</Field>
                        <Field label="Supplier contact no.">{orDash(po.supplier_details.contact_no)}</Field>
                        <Field label="Supply chain role">{orDash(po.supplier_details.supply_chain_role)}</Field>
                        <Field label="Source">{po.source}</Field>
                        <Field label="External ID">{orDash(po.external_id)}</Field>
                        <Field label="PO date">{orDash(po.po_date)}</Field>
                        <Field label="Emailed date">{orDash(po.emailed_date)}</Field>
                        <Field label="Delivery term">{po.delivery_term_days ? `${po.delivery_term_days} days` : '—'}</Field>
                        <Field label="Due date">
                            {orDash(po.due_date)}
                            <OverdueBadgeSlot timing={po.timing} />
                        </Field>
                        <Field label="P.R. no.">{orDash(po.pr_no)}</Field>
                        <Field label="CAF no.">{orDash(po.caf_no)}</Field>
                        <Field label="Mode of procurement">{orDash(po.mode_of_procurement)}</Field>
                        <Field label="Free-text line">{orDash(po.remarks)}</Field>
                        <Field label="Status">
                            <PoProgressBadge status={po.status} progress={po.deliveries.progress} />
                        </Field>
                        {po.closed_at && <Field label="Closed on">{po.closed_at}</Field>}
                    </dl>
                )}

                {tab === 'items' && (
                    <div className="space-y-3">
                        <ResponsiveList columns={itemColumns} rows={po.items} rowKey={(i) => i.id} emptyMessage="This PO has no items." />
                        <div className="flex items-center justify-end gap-4 rounded-md border bg-muted/30 px-3 py-3">
                            <span className="text-sm text-muted-foreground">
                                PO total ({po.items.length} {po.items.length === 1 ? 'line' : 'lines'})
                            </span>
                            <span className="text-lg font-semibold tabular-nums">{formatPhp(po.total)}</span>
                        </div>
                    </div>
                )}

                {tab === 'schedule' && (
                    <div className="space-y-6">
                        <section className="space-y-2">
                            <h3 className="text-base font-medium">Scheduled delivery dates</h3>
                            {po.schedules.length === 0 ? (
                                <p className="text-sm text-muted-foreground">No scheduled dates yet.</p>
                            ) : (
                                <ul className="flex flex-wrap gap-2">
                                    {po.schedules.map((date) => (
                                        <li key={date} className="rounded-md border px-3 py-1.5 text-sm tabular-nums">
                                            {date}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </section>

                        <QuantitySplit po={po} />

                        <section className="space-y-2">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h3 className="text-base font-medium">Extension history</h3>
                                {/* Only people with extension.manage get the button, and only while the PO may be extended. */}
                                {po.extension.allowed && (
                                    <RecordExtensionDialog
                                        poId={po.id}
                                        poNumber={po.po_number}
                                        dueDate={po.due_date}
                                        counting={po.extension.counting}
                                        maxDays={po.extension.max_days}
                                    />
                                )}
                            </div>
                            {po.extension.reason && <p className="text-sm text-muted-foreground">{po.extension.reason}</p>}
                            <ResponsiveList
                                columns={extensionColumns}
                                rows={po.extensions}
                                rowKey={(e) => e.id}
                                emptyMessage="No extensions approved for this PO."
                            />
                        </section>
                    </div>
                )}

                {/* Step 5.2: the PO's deliveries (one IAR each) and the Record delivery button. */}
                {tab === 'deliveries' && <PoDeliveriesPanel poId={po.id} deliveries={po.deliveries} />}

                {/* Step 4.2: the document list, and the PO Bundle upload for people with po.upload-files. */}
                {/* Documents first. Wide screens: the checklist is a side column that stays in view while the page scrolls.
                    Narrower screens: it is a closed bar ABOVE the documents, so the upload form stays on the first screen. */}
                {tab === 'documents' && (
                    <div className="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_21rem]">
                        <div className="min-w-0 space-y-5">
                            <PoDocumentsPanel poId={po.id} isDraft={po.status.value === 'draft'} isReturned={po.status.value === 'escalated'} documents={po.documents} notIdentified={po.checklist.not_identified} />
                        </div>
                        <div className="order-first xl:sticky xl:top-4 xl:order-last xl:max-h-[calc(100vh-2rem)] xl:overflow-y-auto xl:rounded-xl">
                            <PoChecklistPanel poId={po.id} checklist={po.checklist} sections={po.documents.sections} canUpload={po.documents.can_upload} />
                        </div>
                    </div>
                )}

                {tab === 'payments' && po.dv_payments && <PoPaymentsPanel data={po.dv_payments} />}

                {/* Step 8.1a: Flow A, the Recommendation to Terminate, its verification and the approving authority's decision. */}
                {tab === 'termination' && po.termination && <PoTerminationPanel poId={po.id} poNumber={po.po_number} data={po.termination} />}

                {/* Step 8.2a: Flow B, delivered items to be replaced, the advance notice and its letter. */}
                {tab === 'replacements' && po.replacements && <PoReplacementsPanel poId={po.id} poNumber={po.po_number} data={po.replacements} />}

                {tab === 'history' && <PoHistoryList entries={po.history} />}
            </div>
        </>
    );
}

PurchaseOrderShow.layout = {
    breadcrumbs: [
        { title: 'Purchase Orders', href: '/purchase-orders' },
        { title: 'Purchase order', href: '#' },
    ],
};