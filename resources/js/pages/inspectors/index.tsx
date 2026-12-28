import { Head, Link, router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import ConfirmDialog from '@/components/admin/confirm-dialog';
import { useFlashToast } from '@/components/admin/use-flash-toast';
import Heading from '@/components/heading';
import LiveSearchInput from '@/components/live-search-input';
import PaginationBar from '@/components/pagination-bar';
import type { PaginationMeta } from '@/components/pagination-bar';
import ResponsiveList from '@/components/responsive-list';
import type { ListColumn } from '@/components/responsive-list';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useLiveSearch } from '@/hooks/use-live-search';

type InspectorRow = {
    id: number;
    name: string;
    position: string | null;
    area: string | null;
    groups: string | null;
    is_active: boolean;
};

type Paginated = PaginationMeta & { data: InspectorRow[] };

type Props = {
    inspectors: Paginated;
    filters: { search: string };
    canManage: boolean;
};

export default function InspectorsIndex({
    inspectors,
    filters,
    canManage,
}: Props) {
    useFlashToast();

    const search = useLiveSearch({
        url: '/inspectors',
        initial: filters.search ?? '',
        only: ['inspectors', 'filters'],
    });

    const [pendingDeactivate, setPendingDeactivate] =
        useState<InspectorRow | null>(null);
    const [processing, setProcessing] = useState(false);

    const sendActive = (inspector: InspectorRow, active: boolean) => {
        router.patch(
            `/inspectors/${inspector.id}/active`,
            { active },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onError: (errors) =>
                    toast.error(Object.values(errors)[0] ?? 'Action failed.'),
                onFinish: () => {
                    setProcessing(false);
                    setPendingDeactivate(null);
                },
            },
        );
    };

    const toggleActive = (inspector: InspectorRow) => {
        if (inspector.is_active) {
            setPendingDeactivate(inspector);
        } else {
            sendActive(inspector, true);
        }
    };

    const columns: ListColumn<InspectorRow>[] = [
        { key: 'name', header: 'Name', card: 'title', cell: (u) => u.name },
        {
            key: 'area',
            header: 'Area',
            card: 'summary',
            cell: (u) => u.area ?? '—',
        },
        {
            key: 'groups',
            header: 'Supply groups',
            card: 'summary',
            cell: (u) => u.groups ?? '—',
        },
        {
            key: 'status',
            header: 'Status',
            card: 'badge',
            cell: (u) => (
                <Badge variant={u.is_active ? 'default' : 'outline'}>
                    {u.is_active ? 'Active' : 'Inactive'}
                </Badge>
            ),
        },
    ];

    const renderActions = (inspector: InspectorRow) => (
        <>
            <Button asChild size="sm" variant="outline">
                <Link href={`/inspectors/${inspector.id}/edit`}>Edit</Link>
            </Button>
            <Button
                size="sm"
                variant="ghost"
                onClick={() => toggleActive(inspector)}
            >
                {inspector.is_active ? 'Deactivate' : 'Activate'}
            </Button>
        </>
    );

    return (
        <>
            <Head title="Inspectors" />

            <div className="space-y-4 p-4 md:space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Heading
                        title="Inspectors"
                        description="The pool of inspectors who can be named on a delivery"
                    />
                    {canManage && (
                        <Button asChild>
                            <Link href="/inspectors/create">
                                <Plus className="size-4" /> New inspector
                            </Link>
                        </Button>
                    )}
                </div>

                <LiveSearchInput
                    value={search.value}
                    onChange={search.setValue}
                    onClear={search.clear}
                    onSubmit={search.flush}
                    loading={search.loading}
                    placeholder="Search name, area or supply group"
                />

                <ResponsiveList
                    columns={columns}
                    rows={inspectors.data}
                    rowKey={(u) => u.id}
                    renderActions={canManage ? renderActions : undefined}
                    loading={search.loading}
                    emptyMessage="No inspectors found."
                />

                <PaginationBar
                    meta={inspectors}
                    onNavigate={search.goTo}
                    noun="inspectors"
                />
            </div>

            <ConfirmDialog
                open={pendingDeactivate !== null}
                onOpenChange={(open) => {
                    if (!open && !processing) {
                        setPendingDeactivate(null);
                    }
                }}
                title="Deactivate inspector"
                description={`Deactivate ${pendingDeactivate?.name ?? ''}? It stays in the list but is marked Inactive, and it will no longer be offered on deliveries.`}
                confirmLabel="Deactivate"
                destructive
                processing={processing}
                onConfirm={() =>
                    pendingDeactivate && sendActive(pendingDeactivate, false)
                }
            />
        </>
    );
}

InspectorsIndex.layout = {
    breadcrumbs: [{ title: 'Inspectors', href: '/inspectors' }],
};
