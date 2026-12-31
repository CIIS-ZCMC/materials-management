import { Head, Link, router, useForm } from '@inertiajs/react';
import { useFlashToast } from '@/components/admin/use-flash-toast';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import LiveSearchInput from '@/components/live-search-input';
import PaginationBar from '@/components/pagination-bar';
import SupplierSearchBox from '@/components/purchase-orders/supplier-search-box';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useLiveSearch } from '@/hooks/use-live-search';

type Row = { id: number; number: string | null; supplier: string; period: string; evaluated_on: string; total: number | null; rating: string | null };
type Filters = { search: string; status: string; rating: string; sort: string };

const tones: Record<string, string> = {
    Excellent: 'bg-green-700 text-white',
    'Very Satisfactory': 'bg-green-100 text-green-900 dark:bg-green-950 dark:text-green-200',
    Satisfactory: 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200',
    Unsatisfactory: 'bg-red-600 text-white',
};
const columns = 'md:grid md:grid-cols-[2fr_1.5fr_1fr_auto] md:items-center md:gap-4';
const selectClass = 'h-9 rounded-md border border-input bg-background px-3 text-sm';
type Props = { suppliers: { id: number; name: string; is_active: boolean }[]; evaluations: { data: Row[] } & Record<string, unknown>; filters: Filters; ratings: string[] };

export default function Evaluations({ suppliers, evaluations, filters, ratings }: Props) {
    useFlashToast();
    const only = ['evaluations', 'filters'];
    const params = { status: filters.status, rating: filters.rating, sort: filters.sort };
    const search = useLiveSearch({ url: '/evaluations', initial: filters.search, only, params });
    const filtered = Boolean(filters.search || filters.status || filters.rating);
    const form = useForm({ supplier_id: '', period_from: '', period_to: '' });

    return (
        <div className="space-y-6 p-4">
            <Head title="Supplier evaluations" />
            <Heading title="Supplier evaluations" description="Form ZCMC-F-PROC-28B: one supplier over a period" />

            <form
                className="grid items-end gap-3 rounded-lg border p-4 md:grid-cols-[2fr_1fr_1fr_auto]"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/evaluations');
                }}
            >
                <div className="grid gap-1">
                    <Label htmlFor="supplier">Supplier</Label>
                    <SupplierSearchBox id="supplier" options={suppliers} value={form.data.supplier_id} onChange={(v) => form.setData('supplier_id', v)} />
                    <InputError message={form.errors.supplier_id} />
                </div>
                {(['period_from', 'period_to'] as const).map((field) => (
                    <div key={field} className="grid gap-1">
                        <Label htmlFor={field}>{field === 'period_from' ? 'Period from' : 'Period to'}</Label>
                        <Input id={field} type="date" required value={form.data[field]} onChange={(e) => form.setData(field, e.target.value)} />
                        <InputError message={form.errors[field]} />
                    </div>
                ))}
                <Button disabled={form.processing || !form.data.supplier_id}>New evaluation</Button>
            </form>

            <div className="flex flex-wrap items-center gap-2">
                <div className="min-w-0 flex-1 basis-64">
                    <LiveSearchInput
                        value={search.value}
                        onChange={search.setValue}
                        onClear={search.clear}
                        onSubmit={search.flush}
                        loading={search.loading}
                        placeholder="Search supplier name"
                    />
                </div>
                <select aria-label="Status" className={selectClass} value={filters.status} onChange={(e) => search.apply({ status: e.target.value })}>
                    <option value="">All statuses</option>
                    <option value="draft">Draft</option>
                    <option value="final">Finalized</option>
                </select>
                <select aria-label="Rating" className={selectClass} value={filters.rating} onChange={(e) => search.apply({ rating: e.target.value })}>
                    <option value="">All ratings</option>
                    {ratings.map((r) => (
                        <option key={r}>{r}</option>
                    ))}
                </select>
                <select aria-label="Sort" className={selectClass} value={filters.sort} onChange={(e) => search.apply({ sort: e.target.value })}>
                    <option value="">Newest first</option>
                    <option value="lowest">Lowest score first</option>
                    <option value="highest">Highest score first</option>
                </select>
            </div>

            <div className="divide-y rounded-lg border">
                {evaluations.data.length === 0 && (
                    <p className="p-4 text-sm text-muted-foreground">{filtered ? 'Nothing matches these filters.' : 'No evaluations yet.'}</p>
                )}
                {evaluations.data.length > 0 && (
                    <div className={`hidden bg-muted/50 px-4 py-2 text-xs font-medium text-muted-foreground ${columns}`}>
                        <span>Supplier</span>
                        <span>Period covered</span>
                        <span>Evaluation date</span>
                        <span className="w-44 text-right">Result</span>
                    </div>
                )}
                {evaluations.data.map((row) => (
                    <Link key={row.id} href={`/evaluations/${row.id}`} className={`block space-y-1 p-4 hover:bg-muted/50 md:space-y-0 ${columns}`}>
                        <div className="min-w-0">
                            <p className="font-medium break-words">{row.supplier}</p>
                            <p className="text-xs text-muted-foreground">{row.number ?? 'Not numbered yet'}</p>
                        </div>
                        <p className="text-sm font-medium">
                            <span className="text-muted-foreground md:hidden">Period: </span>
                            {row.period}
                        </p>
                        <p className="text-sm font-medium">
                            <span className="text-muted-foreground md:hidden">Evaluated: </span>
                            {row.evaluated_on}
                        </p>
                        <div className="md:w-44 md:text-right">
                            <Badge variant="secondary" className={row.number && row.rating ? tones[row.rating] : undefined}>
                                {row.number ? `${row.total}% ${row.rating}` : 'Draft'}
                            </Badge>
                        </div>
                    </Link>
                ))}
            </div>
            <PaginationBar meta={evaluations as never} onNavigate={(url) => url && router.get(url)} noun="evaluations" />
        </div>
    );
}

Evaluations.layout = { breadcrumbs: [{ title: 'Supplier evaluations', href: '/evaluations' }] };
