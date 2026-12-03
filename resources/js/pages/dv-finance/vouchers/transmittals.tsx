import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import Heading from '@/components/heading';
import PaginationBar from '@/components/pagination-bar';
import type { PaginationMeta } from '@/components/pagination-bar';
import { Notice } from '@/components/section-card';
import { Button } from '@/components/ui/button';

// Step 7.2: the IAR transmittals (read only). A transmittal is a DATED LIST of DVs with no number of its own. Printing and adding a DV
// to the day's transmittal come in step 7.2b, so this list stays empty until then.
type Row = { id: number; date: string; count: number; vouchers: { id: number; number: string; remarks: string | null }[] };

export default function Transmittals({ transmittals, mode }: { transmittals: PaginationMeta & { data: Row[] }; mode: string }) {
    return (
        <>
            <Head title="IAR transmittals" />

            <div className="space-y-4 p-4 md:space-y-6">
                <Button asChild variant="outline" size="sm">
                    <Link href="/dv-finance">
                        <ArrowLeft className="size-4" /> DV & Finance
                    </Link>
                </Button>

                <Heading title="IAR transmittals" description={mode === 'per_dv' ? 'One transmittal for each DV.' : 'One transmittal for each day: a dated list of DVs.'} />

                <Notice tone="warning">Printing and adding DVs to a transmittal come in the next step. This page only lists what exists.</Notice>

                {transmittals.data.length === 0 ? (
                    <p className="rounded-lg border border-dashed px-3 py-6 text-center text-sm text-muted-foreground">No transmittals yet.</p>
                ) : (
                    <div className="space-y-3">
                        {transmittals.data.map((t) => (
                            <div key={t.id} className="rounded-xl border p-4">
                                <p className="font-medium">
                                    {t.date} <span className="text-sm font-normal text-muted-foreground">· {t.count} DV{t.count === 1 ? '' : 's'}</span>
                                </p>
                                <ul className="mt-2 space-y-1 text-sm">
                                    {t.vouchers.map((v) => (
                                        <li key={v.id}>
                                            <Link href={`/dv-finance/vouchers/${v.id}`} className="font-mono underline-offset-4 hover:underline">
                                                {v.number}
                                            </Link>
                                            {v.remarks ? <span className="text-muted-foreground"> · {v.remarks}</span> : null}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        ))}
                    </div>
                )}

                <PaginationBar meta={transmittals} onNavigate={(url) => url && router.get(url)} noun="transmittals" />
            </div>
        </>
    );
}

Transmittals.layout = {
    breadcrumbs: [
        { title: 'DV & Finance', href: '/dv-finance' },
        { title: 'IAR transmittals', href: '/dv-finance/transmittals' },
    ],
};
