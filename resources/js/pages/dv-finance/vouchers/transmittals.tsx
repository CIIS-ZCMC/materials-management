import { Head, Link, router, useForm } from '@inertiajs/react';
import { Download, ExternalLink, FileCheck2, Printer, Upload } from 'lucide-react';
import { useState } from 'react';
import DvNav from '@/components/dv-finance/dv-nav';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import PaginationBar from '@/components/pagination-bar';
import type { PaginationMeta } from '@/components/pagination-bar';

// Steps 7.2 and 7.2b: the IAR transmittals. A transmittal is a DATED LIST of DVs with no number of its own. A DV joins the transmittal of
// the day when it is printed; each transmittal can be printed or downloaded here (the server checks dv.prepare).
type Row = { id: number; date: string; count: number; vouchers: { id: number; number: string; remarks: string | null }[]; signed: SignedCopy[] };
type SignedCopy = { id: number; name: string; uploaded_by: string | null; uploaded_at: string; url: string; missing: string[] };

// Decision 90: the signed paper list of one transmittal. Every upload is kept; the newest is shown first.
function SignedCopies({ transmittal, canUpload }: { transmittal: Row; canUpload: boolean }) {
    const form = useForm<{ file: File | null }>({ file: null });
    const [picker, setPicker] = useState(0);
    const [latest, ...older] = transmittal.signed;
    const upload = () =>
        form.post(`/dv-finance/transmittals/${transmittal.id}/signed`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setPicker((n) => n + 1);
            },
        });
    const line = (copy: SignedCopy) => (
        <p key={copy.id}>
            <a href={copy.url} target="_blank" rel="noreferrer" className="underline underline-offset-4">
                {copy.name}
            </a>
            <span className="text-muted-foreground"> · {copy.uploaded_at}{copy.uploaded_by ? `, ${copy.uploaded_by}` : ''}</span>
        </p>
    );

    return (
        <div className="mt-3 space-y-2 border-t pt-3 text-sm">
            <p className="font-medium">Signed copy</p>
            {latest ? (
                <div className="flex flex-wrap items-center gap-3 rounded-lg border-2 border-green-600 bg-green-50 px-4 py-3 text-green-900 dark:bg-green-950/40 dark:text-green-100">
                    <FileCheck2 className="size-7 shrink-0" />
                    <div className="min-w-0 flex-1 basis-48">
                        <p className="text-base font-semibold">Signed copy uploaded</p>
                        <p className="break-all">{latest.name}</p>
                        <p className="opacity-80">
                            {latest.uploaded_at}
                            {latest.uploaded_by ? ` by ${latest.uploaded_by}` : ''}
                        </p>
                    </div>
                    <Button asChild size="sm" className="bg-green-700 text-white hover:bg-green-800">
                        <a href={latest.url} target="_blank" rel="noreferrer">
                            <ExternalLink className="size-4" /> View signed copy
                        </a>
                    </Button>
                </div>
            ) : (
                <p className="rounded-lg border border-dashed px-4 py-3 text-muted-foreground">Not uploaded yet.</p>
            )}
            {latest && latest.missing.length > 0 && (
                <p className="text-amber-700 dark:text-amber-400">Added after this copy was uploaded: {latest.missing.join(', ')}. Have the list signed again and upload it.</p>
            )}
            {older.length > 0 && (
                <details>
                    <summary className="cursor-pointer text-muted-foreground">Earlier copies ({older.length})</summary>
                    <div className="mt-1 space-y-1">{older.map(line)}</div>
                </details>
            )}
            {canUpload && (
                <div className="flex flex-wrap items-center gap-2">
                    <Input key={picker} type="file" aria-label={`Signed copy of the transmittal of ${transmittal.date}`} accept=".pdf,.jpg,.jpeg,.png" className="w-full sm:w-72" onChange={(e) => form.setData('file', e.target.files?.[0] ?? null)} />
                    <Button size="sm" disabled={!form.data.file || form.processing} onClick={upload}>
                        <Upload className="size-4" /> {latest ? 'Upload a newer copy' : 'Upload signed copy'}
                    </Button>
                </div>
            )}
            <InputError message={form.errors.file} />
        </div>
    );
}

export default function Transmittals({ transmittals, mode, can_print, can_upload, can_reviews }: { transmittals: PaginationMeta & { data: Row[] }; mode: string; can_print: boolean; can_upload: boolean; can_reviews: boolean }) {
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
                                <SignedCopies transmittal={t} canUpload={can_upload} />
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
