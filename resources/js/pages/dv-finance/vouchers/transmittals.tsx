import { Head, Link, router } from '@inertiajs/react';
import { Download, Printer } from 'lucide-react';
import DvNav from '@/components/dv-finance/dv-nav';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import PaginationBar from '@/components/pagination-bar';
import type { PaginationMeta } from '@/components/pagination-bar';

// Steps 7.2 and 7.2b: the IAR transmittals. A transmittal is a DATED LIST of DVs with no number of its own. A DV joins the transmittal of
// the day when it is printed; each transmittal can be printed or downloaded here (the server checks dv.prepare).
type Row = { id: number; date: string; count: number; vouchers: { id: number; number: string; remarks: string | null }[] };

export default function Transmittals({ transmittals, mode, can_print, can_reviews }: { transmittals: PaginationMeta & { data: Row[] }; mode: string; can_print: boolean; can_reviews: boolean }) {
    return (
        <>
            <Head title="IAR transmittals" />

            <div className="space-y-4 p-4 md:space-y-6">
                <Heading title="DV & Finance" description={can_reviews ? 'Part 4: review the supplier documents, then prepare the DV.' : 'Part 4: hand the DV over, confirm receipt, pay or return it.'} />

                <DvNav showReviews={can_reviews} />

                <p className="text-sm text-muted-foreground">{mode === 'per_dv' ? 'One transmittal for each DV.' : 'One transmittal for each day: a dated list of DVs.'}</p>

                {transmittals.data.length === 0 ? (
                    <p className="rounded-lg border border-dashed px-3 py-6 text-center text-sm text-muted-foreground">No transmittals yet.</p>
                ) : (
                    <div className="space-y-3">
                        {transmittals.data.map((t) => (
                            <div key={t.id} className="rounded-xl border p-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <p className="font-medium">
                                        {t.date} <span className="text-sm font-normal text-muted-foreground">· {t.count} DV{t.count === 1 ? '' : 's'}</span>
                                    </p>
                                    {can_print && (
                                        <div className="flex flex-wrap gap-2">
                                            <Button asChild size="sm" variant="outline">
                                                <a href={`/dv-finance/transmittals/${t.id}/print`} target="_blank" rel="noreferrer">
                                                    <Printer className="size-4" /> Print
                                                </a>
                                            </Button>
                                            <Button asChild size="sm" variant="outline">
                                                <a href={`/dv-finance/transmittals/${t.id}/print?download=1`}>
                                                    <Download className="size-4" /> Download PDF
                                                </a>
                                            </Button>
                                        </div>
                                    )}
                                </div>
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
