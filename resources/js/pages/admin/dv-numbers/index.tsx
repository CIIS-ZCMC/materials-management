import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { useFlashToast } from '@/components/admin/use-flash-toast';
import Heading from '@/components/heading';
import LiveSearchInput from '@/components/live-search-input';
import PaginationBar from '@/components/pagination-bar';
import type { PaginationMeta } from '@/components/pagination-bar';
import ResponsiveList from '@/components/responsive-list';
import type { ListColumn } from '@/components/responsive-list';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useLiveSearch } from '@/hooks/use-live-search';

// Step 7.2: Admin screen for the DV number counters (one per year) and the voided numbers. Same layout as the IAR numbers screen.
type SeriesRow = { year: number; next_number: number; next_formatted: string; last_recorded: string | null; used_count: number; void_count: number; exists: boolean };
type VoidedRow = { id: number; number: string; void_reason: string | null; voided_by: string | null; voided_at: string | null; voucher_id: number | null };

type Props = {
    series: SeriesRow[];
    voided: PaginationMeta & { data: VoidedRow[] };
    filters: { search: string };
    currentYear: number;
};

export default function DvNumbersIndex({ series, voided, filters, currentYear }: Props) {
    useFlashToast();

    const search = useLiveSearch({ url: '/admin/dv-numbers', initial: filters.search ?? '', only: ['voided', 'filters'] });
    const [open, setOpen] = useState(false);
    const form = useForm({ year: String(currentYear), next_number: '' });

    const openFor = (row?: SeriesRow) => {
        form.clearErrors();
        form.setData({ year: String(row?.year ?? currentYear), next_number: row ? String(row.next_number) : '' });
        setOpen(true);
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.put('/admin/dv-numbers/counter', { preserveScroll: true, onSuccess: () => setOpen(false) });
    };

    const seriesColumns: ListColumn<SeriesRow>[] = [
        { key: 'year', header: 'Year', card: 'title', cell: (s) => s.year },
        { key: 'next', header: 'Next number', card: 'summary', cell: (s) => <span className="font-mono">{s.next_formatted}</span> },
        { key: 'last', header: 'Last recorded', cell: (s) => <span className="font-mono">{s.last_recorded ?? '—'}</span> },
        { key: 'used', header: 'Used', cell: (s) => s.used_count },
        { key: 'void', header: 'Voided', cell: (s) => s.void_count },
        { key: 'status', header: 'Status', card: 'badge', cell: (s) => <Badge variant={s.exists ? 'default' : 'outline'}>{s.exists ? 'Active' : 'Not started'}</Badge> },
    ];

    const voidedColumns: ListColumn<VoidedRow>[] = [
        { key: 'number', header: 'DV number', card: 'title', cell: (n) => <span className="font-mono">{n.number}</span> },
        { key: 'reason', header: 'Reason', card: 'summary', cell: (n) => n.void_reason ?? '—' },
        { key: 'by', header: 'Voided by', cell: (n) => n.voided_by ?? '—' },
        { key: 'on', header: 'Voided on', cell: (n) => n.voided_at ?? '—' },
        { key: 'dv', header: 'DV', cell: (n) => (n.voucher_id ? `#${n.voucher_id}` : '—') },
    ];

    return (
        <>
            <Head title="DV numbers" />

            <div className="space-y-6 p-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Heading title="DV numbers" description="One series per year, like V-26-0001. The format is set in config (dv.numbering)." />
                    <Button onClick={() => openFor()}>Set counter</Button>
                </div>

                <section className="space-y-3">
                    <h2 className="text-base font-semibold">Series</h2>
                    <ResponsiveList
                        columns={seriesColumns}
                        rows={series}
                        rowKey={(s) => s.year}
                        renderActions={(s) => (
                            <Button size="sm" variant="outline" onClick={() => openFor(s)}>
                                Set counter
                            </Button>
                        )}
                        emptyMessage="No series yet."
                    />
                    <p className="text-sm text-muted-foreground">The next number is only a suggestion. A number is used up when a DV is generated. A voided number is never used again.</p>
                </section>

                <section className="space-y-3">
                    <h2 className="text-base font-semibold">Voided numbers</h2>
                    <LiveSearchInput value={search.value} onChange={search.setValue} onClear={search.clear} onSubmit={search.flush} loading={search.loading} placeholder="Search number or reason" />
                    <ResponsiveList columns={voidedColumns} rows={voided.data} rowKey={(n) => n.id} loading={search.loading} emptyMessage="No voided numbers." />
                    <PaginationBar meta={voided} onNavigate={search.goTo} noun="voided numbers" />
                </section>
            </div>

            <Dialog open={open} onOpenChange={(value) => !form.processing && setOpen(value)}>
                <DialogContent>
                    <form onSubmit={submit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>Set counter</DialogTitle>
                            <DialogDescription>The next suggested number will start from this value. It must be above the highest number already recorded for that year.</DialogDescription>
                        </DialogHeader>

                        <div className="space-y-2">
                            <Label htmlFor="dv-year">Year</Label>
                            <Input id="dv-year" inputMode="numeric" value={form.data.year} onChange={(e) => form.setData('year', e.target.value)} />
                            {form.errors.year && <p className="text-sm text-destructive">{form.errors.year}</p>}
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="dv-next">Next number (digits only, e.g. 25)</Label>
                            <Input id="dv-next" inputMode="numeric" value={form.data.next_number} onChange={(e) => form.setData('next_number', e.target.value)} />
                            {form.errors.next_number && <p className="text-sm text-destructive">{form.errors.next_number}</p>}
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" disabled={form.processing} onClick={() => setOpen(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                Set counter
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

DvNumbersIndex.layout = {
    breadcrumbs: [{ title: 'DV numbers', href: '/admin/dv-numbers' }],
};
