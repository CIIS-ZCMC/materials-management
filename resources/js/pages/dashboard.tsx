import { Head } from '@inertiajs/react';
import { AlertTriangle, ClipboardList, Package, Truck } from 'lucide-react';
import {
    DvStatusWidget,
    FinanceReturnsWidget,
    OverdueWidget,
    PaymentPipelineWidget,
    ReplacementQueueWidget,
    TerminationQueueWidget,
    PendingDvWidget,
    PoStatusWidget,
    PropertyWidget,
    SupplierWidget,
    TransactionsWidget,
} from '@/components/dashboard/dashboard-widgets';
import { PaymentAgeWidget } from '@/components/dashboard/payment-age-widget';
import { WhatsNewWidget } from '@/components/dashboard/whats-new-widget';
import type { DashboardWidgets } from '@/components/dashboard/dashboard-types';
import { EmptyNote, Masonry, PlaceholderWidget, StatCard } from '@/components/dashboard/widget-card';
import { dashboard } from '@/routes';

// Step 9.1. The server sends only the widgets this user may see (the rest are null), so there is no access
// check here. Widgets for steps that are not built yet arrive in `placeholders` (config/dashboard.php).
export default function Dashboard({ widgets }: { widgets: DashboardWidgets }) {
    const { po_status, overdue, transactions, suppliers, property, pending_dvs, dv_status, finance_returns, payment_pipeline, payment_age, termination_queue, replacement_queue, whats_new, placeholders } = widgets;

    const hasStats = po_status || overdue || transactions || property;
    const hasWidgets = overdue || po_status || transactions || suppliers || property || pending_dvs || dv_status || finance_returns || payment_pipeline || payment_age || termination_queue || replacement_queue || whats_new;

    return (
        <>
            <Head title="Dashboard" />
            <div className="flex flex-1 flex-col gap-5 p-4">
                <div>
                    <h1 className="text-xl font-semibold tracking-tight">Overview</h1>
                    <p className="text-sm text-muted-foreground">As of {widgets.as_of}</p>
                </div>

                {!hasStats && !hasWidgets && placeholders.length === 0 && (
                    <EmptyNote>There is nothing to show for your role yet.</EmptyNote>
                )}

                {hasStats && (
                    <div className="grid grid-cols-[repeat(auto-fit,minmax(13rem,1fr))] gap-3">
                        {po_status && (
                            <StatCard
                                title="Open POs"
                                value={po_status.open_total}
                                icon={ClipboardList}
                                hint={`${po_status.closed_total} closed`}
                                href="/purchase-orders"
                                newCount={whats_new?.counts.pos}
                            />
                        )}
                        {overdue && (
                            <StatCard
                                title="Overdue POs"
                                value={overdue.total}
                                icon={AlertTriangle}
                                alert={overdue.total > 0}
                                hint={overdue.grace_days === null ? 'Grace period not set' : `${overdue.past_grace} past grace period`}
                            />
                        )}
                        {transactions && (
                            <StatCard
                                title="Deliveries today"
                                value={transactions.today}
                                icon={Truck}
                                hint={`${transactions.total} in total`}
                                href={whats_new?.counts.deliveries_can_open ? '/deliveries' : undefined}
                                newCount={whats_new?.counts.deliveries}
                            />
                        )}
                        {property && (
                            <StatCard
                                title="Property documents pending"
                                value={property.pending_decision + property.pending_documents}
                                icon={Package}
                                hint={`${property.pending_decision} to decide · ${property.pending_documents} need documents`}
                                href="/property-documents?tab=pending"
                                newCount={whats_new?.counts.property}
                            />
                        )}
                    </div>
                )}

                {hasWidgets && (
                    <Masonry>
                        {whats_new && <WhatsNewWidget data={whats_new} />}
                        {overdue && <OverdueWidget data={overdue} />}
                        {payment_age && <PaymentAgeWidget data={payment_age} />}
                        {po_status && <PoStatusWidget data={po_status} />}
                        {transactions && <TransactionsWidget data={transactions} />}
                        {suppliers && <SupplierWidget data={suppliers} />}
                        {property && <PropertyWidget data={property} />}
                        {pending_dvs && <PendingDvWidget data={pending_dvs} />}
                        {finance_returns && <FinanceReturnsWidget data={finance_returns} />}
                        {dv_status && <DvStatusWidget data={dv_status} />}
                        {payment_pipeline && <PaymentPipelineWidget data={payment_pipeline} />}
                        {termination_queue && <TerminationQueueWidget data={termination_queue} />}
                        {replacement_queue && <ReplacementQueueWidget data={replacement_queue} />}
                    </Masonry>
                )}

                {placeholders.length > 0 && (
                    <section className="space-y-3">
                        <h2 className="text-sm font-medium text-muted-foreground">Coming with later steps</h2>
                        <div className="grid grid-cols-[repeat(auto-fit,minmax(16rem,1fr))] gap-3">
                            {placeholders.map((card) => (
                                <PlaceholderWidget key={card.key} title={card.title} description={card.description} step={card.step} />
                            ))}
                        </div>
                    </section>
                )}
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
    ],
};