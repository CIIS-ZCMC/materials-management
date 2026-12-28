import { Head } from '@inertiajs/react';
import InspectorForm from '@/components/inspectors/inspector-form';
import Heading from '@/components/heading';

export default function CreateInspector() {
    return (
        <>
            <Head title="New inspector" />

            <div className="max-w-4xl space-y-6 p-4">
                <Heading
                    title="New inspector"
                    description="Add someone to the pool of inspectors"
                />
                <InspectorForm mode="create" />
            </div>
        </>
    );
}

CreateInspector.layout = {
    breadcrumbs: [
        { title: 'Inspectors', href: '/inspectors' },
        { title: 'New inspector', href: '/inspectors/create' },
    ],
};
