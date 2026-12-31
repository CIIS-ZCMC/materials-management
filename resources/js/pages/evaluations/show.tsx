import { Head, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Printer } from 'lucide-react';
import { useState } from 'react';
import ConfirmDialog from '@/components/admin/confirm-dialog';
import { useFlashToast } from '@/components/admin/use-flash-toast';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Line = { points: number; label: string };
type Suggestion = { key: string | null; percent: number | null; good: number | null; of: number | null };
type Details = {
    contact_person: string | null; address: string | null; contact_no: string | null; evaluation_date: string;
    choices: Record<string, string | null>; remarks: Record<string, string>; improvement: boolean; blacklisting: boolean;
    evaluator_name: string | null; designation: string | null; department: string | null;
};
type Evaluation = {
    id: number; number: string | null; final: boolean; supplier: string; period: string; details: Details;
    suggested: Record<string, Suggestion>; criteria: Record<string, { title: string; measure: string | null; options: Record<string, Line> }>;
    total: number | null; rating: string | null;
};

const boxes = [
    ['contact_person', 'Contact person'], ['address', 'Address'], ['contact_no', 'Contact number'],
    ['evaluator_name', 'Evaluated by'], ['designation', 'Designation'], ['department', 'Department / Section / Unit'],
] as const;

export default function Evaluation({ evaluation: e, provisional }: { evaluation: Evaluation; provisional: boolean }) {
    useFlashToast();
    const form = useForm<Details>({ ...e.details, remarks: { ...e.details.remarks } });
    const errors = form.errors as Record<string, string | undefined>;
    const finalizeError = (usePage().props.errors as Record<string, string>).finalize;
    const url = `/evaluations/${e.id}`;
    const [asking, setAsking] = useState<'back' | 'finalize' | 'delete' | null>(null);

    const act = () => {
        const done = { preserveScroll: true, onFinish: () => setAsking(null) };

        if (asking === 'back') router.get('/evaluations');
        if (asking === 'finalize') router.post(`${url}/finalize`, {}, done);
        if (asking === 'delete') router.delete(url, done);
    };
    const questions = {
        back: { title: 'Leave without saving?', description: 'Your unsaved changes will be lost.', confirmLabel: 'Leave', destructive: true },
        finalize: { title: 'Finalize this evaluation?', description: 'It gets its SPES number and can no longer be changed or deleted.', confirmLabel: 'Finalize', destructive: false },
        delete: { title: 'Delete this draft?', description: 'This cannot be undone.', confirmLabel: 'Delete draft', destructive: true },
    };

    return (
        <div className="max-w-4xl space-y-6 p-4">
            <Head title={e.number ?? 'Evaluation draft'} />
            <Button type="button" variant="ghost" size="sm" className="-ml-2" onClick={() => (form.isDirty && !e.final ? setAsking('back') : router.get('/evaluations'))}>
                <ArrowLeft className="size-4" /> Back to evaluations
            </Button>
            <Heading title={e.supplier} description={`${e.number ?? 'Draft'} · Period covered: ${e.period}`} />
            {provisional && (
                <p className="rounded-lg border border-amber-500 bg-amber-500/10 p-3 text-sm">
                    The scoring lines are provisional, pending the office’s confirmation.
                </p>
            )}

            <form
                className="space-y-6"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.patch(url, { preserveScroll: true, onSuccess: () => form.setDefaults() });
                }}
            >
                <fieldset disabled={e.final} className="space-y-6">
                    {Object.entries(e.criteria).map(([key, criterion]) => {
                        const s = e.suggested[key];

                        return (
                            <div key={key} className="space-y-2 rounded-lg border p-4">
                                <p className="font-semibold">{criterion.title}</p>
                                <p className="text-sm text-muted-foreground">
                                    {!criterion.measure
                                        ? 'Not recorded by the system: choose a line.'
                                        : s.percent === null
                                          ? `No records in this period for: ${criterion.measure}.`
                                          : `Records show ${s.percent}% (${s.good} of ${s.of} ${criterion.measure}).`}
                                </p>
                                {Object.entries(criterion.options).map(([option, line]) => (
                                    <label key={option} className="flex items-start gap-2 text-sm">
                                        <input
                                            type="radio"
                                            name={key}
                                            className="mt-1"
                                            checked={form.data.choices[key] === option}
                                            onChange={() => form.setData('choices', { ...form.data.choices, [key]: option })}
                                        />
                                        <span className="flex-1">{line.label}</span>
                                        {s.key === option && <span className="text-xs text-muted-foreground">suggested</span>}
                                        <span className="w-10 text-right font-medium">{line.points}%</span>
                                    </label>
                                ))}
                                <Input
                                    placeholder="Remarks (required if you change the suggestion)"
                                    value={form.data.remarks[key] ?? ''}
                                    onChange={(event) => form.setData('remarks', { ...form.data.remarks, [key]: event.target.value })}
                                />
                                <InputError message={errors[`remarks.${key}`] ?? errors[`choices.${key}`]} />
                            </div>
                        );
                    })}

                    <div className="grid gap-3 md:grid-cols-2">
                        {boxes.map(([field, label]) => (
                            <div key={field} className="grid gap-1">
                                <Label htmlFor={field}>{label}</Label>
                                <Input id={field} value={form.data[field] ?? ''} onChange={(event) => form.setData(field, event.target.value)} />
                                <InputError message={errors[field]} />
                            </div>
                        ))}
                        <div className="grid gap-1">
                            <Label htmlFor="evaluation_date">Evaluation date</Label>
                            <Input id="evaluation_date" type="date" value={form.data.evaluation_date} onChange={(event) => form.setData('evaluation_date', event.target.value)} />
                            <InputError message={errors.evaluation_date} />
                        </div>
                    </div>

                    <div className="flex gap-6 text-sm">
                        <span className="font-medium">Recommendations:</span>
                        {(['improvement', 'blacklisting'] as const).map((field) => (
                            <label key={field} className="flex items-center gap-2 capitalize">
                                <input type="checkbox" checked={form.data[field]} onChange={(event) => form.setData(field, event.target.checked)} />
                                {field}
                            </label>
                        ))}
                    </div>
                </fieldset>

                <p className="text-lg font-semibold">
                    Saved total: {e.total === null ? 'choose all three lines' : `${e.total}% · ${e.rating}`}
                </p>
                <InputError message={finalizeError} />

                <div className="flex flex-wrap gap-2">
                    {!e.final && (
                        <>
                            <Button disabled={form.processing || !form.isDirty}>Save draft</Button>
                            <Button
                                type="button"
                                variant="secondary"
                                disabled={form.isDirty}
                                onClick={() => setAsking('finalize')}
                            >
                                Finalize
                            </Button>
                            <Button type="button" variant="ghost" onClick={() => setAsking('delete')}>
                                Delete draft
                            </Button>
                        </>
                    )}
                    <Button asChild variant="outline">
                        <a href={`${url}/print`} target="_blank" rel="noreferrer">
                            <Printer className="size-4" /> Print
                        </a>
                    </Button>
                </div>
                {!e.final && <p className="text-xs text-muted-foreground">Save before finalizing. A finalized evaluation gets its SPES number and cannot be changed.</p>}
            </form>

            {asking && <ConfirmDialog open onOpenChange={(open) => !open && setAsking(null)} onConfirm={act} {...questions[asking]} />}
        </div>
    );
}

Evaluation.layout = { breadcrumbs: [{ title: 'Supplier evaluations', href: '/evaluations' }] };
