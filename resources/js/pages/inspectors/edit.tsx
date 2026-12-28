import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { toast } from 'sonner';
import ConfirmDialog from '@/components/admin/confirm-dialog';
import { useFlashToast } from '@/components/admin/use-flash-toast';
import InspectorForm from '@/components/inspectors/inspector-form';
import type { EditableInspector } from '@/components/inspectors/inspector-form';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

type Props = {
    inspector: EditableInspector;
};

export default function EditInspector({ inspector }: Props) {
    useFlashToast();

    const [confirmOpen, setConfirmOpen] = useState(false);
    const [processing, setProcessing] = useState(false);

    const sendActive = (active: boolean) => {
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
                    setConfirmOpen(false);
                },
            },
        );
    };

    return (
        <>
            <Head title={`Edit ${inspector.name}`} />

            <div className="max-w-4xl space-y-6 p-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-3">
                        <Heading
                            title={inspector.name}
                            description="Edit inspector"
                        />
                        <Badge
                            variant={
                                inspector.is_active ? 'default' : 'outline'
                            }
                        >
                            {inspector.is_active ? 'Active' : 'Inactive'}
                        </Badge>
                    </div>

                    <Button
                        type="button"
                        variant={
                            inspector.is_active ? 'destructive' : 'default'
                        }
                        onClick={() =>
                            inspector.is_active
                                ? setConfirmOpen(true)
                                : sendActive(true)
                        }
                    >
                        {inspector.is_active ? 'Deactivate' : 'Activate'}
                    </Button>
                </div>

                <InspectorForm mode="edit" inspector={inspector} />
            </div>

            <ConfirmDialog
                open={confirmOpen}
                onOpenChange={(open) => {
                    if (!processing) {
                        setConfirmOpen(open);
                    }
                }}
                title="Deactivate inspector"
                description={`Deactivate ${inspector.name}? It stays in the list but is marked Inactive, and it will no longer be offered on deliveries.`}
                confirmLabel="Deactivate"
                destructive
                processing={processing}
                onConfirm={() => sendActive(false)}
            />
        </>
    );
}

EditInspector.layout = {
    breadcrumbs: [
        { title: 'Inspectors', href: '/inspectors' },
        { title: 'Edit inspector', href: '/inspectors' },
    ],
};
