import { router } from '@inertiajs/react';
import { Check, CircleCheck, ExternalLink, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { Notice, SectionCard } from '@/components/section-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

// Step 4.8f: the PO's Procurement checklist, read only, on the payment review. One button confirms that all
// papers match; only the exceptions get a note. The data comes from ProcurementCheckService.
export type ProcurementData = {
    filled: boolean;
    form: string;
    remarks: string | null;
    required_total: number;
    required_ok: number;
    items: { key: string; label: string; required: boolean; state: string | null; state_label: string; note: string | null; page: number | null; exception: string | null }[];
    pdf_url: string | null;
    has_scan: boolean;
    changed: boolean;
    match: { matched: boolean; by: string | null; at: string | null } | null;
};

export default function ProcurementBlock({ data, canEdit, url }: { data: ProcurementData | null; canEdit: boolean; url: string }) {
    // React state: the notes of the flagged papers (paper key => note). A key that is present is flagged.
    const [exceptions, setExceptions] = useState<Record<string, string>>(() =>
        Object.fromEntries((data?.items ?? []).filter((item) => item.exception).map((item) => [item.key, item.exception as string])),
    );
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    if (data === null) {
        return (
            <SectionCard title="Procurement checklist">
                <p className="text-sm text-muted-foreground">Not recorded for this review (it was started before this feature).</p>
            </SectionCard>
        );
    }

    if (!data.filled) {
        return (
            <SectionCard title="Procurement checklist">
                <p className="text-sm text-muted-foreground">Not filled: Procurement marked nothing on this PO when the review started.</p>
            </SectionCard>
        );
    }

    const flagged = Object.keys(exceptions).length;
    const noteMissing = Object.values(exceptions).some((note) => note.trim() === '');

    // Saved = what is on the screen is what the server holds, so there is nothing to send.
    const savedExceptions = data.items.filter((item) => item.exception);
    const saved =
        data.match !== null && flagged === savedExceptions.length && savedExceptions.every((item) => exceptions[item.key] === item.exception);
    const count = (n: number) => `${n} ${n === 1 ? 'exception' : 'exceptions'}`;

    function save() {
        router.put(
            url,
            { procurement: { exceptions } },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => {
                    setBusy(true);
                    setError(null);
                },
                onError: (errors: Record<string, string>) => setError(Object.values(errors)[0] ?? 'This could not be saved.'),
                onFinish: () => setBusy(false),
            },
        );
    }

    function toggle(key: string) {
        setExceptions((current) => {
            const next = { ...current };

            if (key in next) {
                delete next[key];
            } else {
                next[key] = '';
            }

            return next;
        });
    }

    return (
        <SectionCard title="Procurement checklist" description="Check that the attached papers match. Flag only the ones that do not.">
            <div className="space-y-3">
                <p className="text-sm font-medium">{data.form}</p>
                <p className="text-sm text-muted-foreground">
                    {data.required_ok} of {data.required_total} required papers OK or N/A.
                    {data.has_scan ? ' The scanned checklist is in the combined PDF.' : ''}
                </p>
                {data.changed && <Notice tone="warning">Procurement's marks changed after this review started. Open the PO to see them.</Notice>}
                {data.remarks && (
                    <p className="rounded-md bg-muted/50 px-3 py-2 text-sm break-words">
                        <span className="font-medium">Remarks:</span> {data.remarks}
                    </p>
                )}
                {data.match && (
                    <div
                        role="status"
                        className={`flex items-start gap-3 rounded-lg border-2 px-4 py-3 ${
                            data.match.matched
                                ? 'border-green-600 bg-green-50 text-green-900 dark:bg-green-950/40 dark:text-green-100'
                                : 'border-amber-500 bg-amber-50 text-amber-900 dark:bg-amber-950/40 dark:text-amber-100'
                        }`}
                    >
                        {data.match.matched ? <CircleCheck className="mt-0.5 size-6 shrink-0" /> : <TriangleAlert className="mt-0.5 size-6 shrink-0" />}
                        <div className="min-w-0">
                            <p className="text-base font-semibold">{data.match.matched ? 'All papers match' : 'Exceptions recorded'}</p>
                            <p className="text-sm break-words">
                                Checked by {data.match.by ?? '—'} on {data.match.at ?? '—'}
                            </p>
                        </div>
                    </div>
                )}
                {error && <Notice tone="danger">{error}</Notice>}

                <ul className="max-h-96 space-y-1 overflow-y-auto">
                    {data.items.map((item) => (
                        <li key={item.key} className="space-y-1 rounded-md border bg-background px-3 py-2">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <p className="min-w-0 flex-1 basis-56 text-sm break-words">{item.label}</p>
                                <Badge variant={item.state === 'missing' ? 'destructive' : 'outline'}>{item.state_label}</Badge>
                                {item.page !== null && data.pdf_url && (
                                    <Button asChild size="sm" variant="outline">
                                        <a href={`${data.pdf_url}#page=${item.page}`} target="_blank" rel="noreferrer">
                                            <ExternalLink className="size-4" /> Go to page {item.page}
                                        </a>
                                    </Button>
                                )}
                                {canEdit && (
                                    <Button type="button" size="sm" variant="ghost" onClick={() => toggle(item.key)}>
                                        {item.key in exceptions ? 'Remove flag' : 'Flag'}
                                    </Button>
                                )}
                            </div>
                            {item.note && <p className="text-xs break-words text-muted-foreground">Procurement: {item.note}</p>}
                            {canEdit && item.key in exceptions ? (
                                <Input
                                    aria-label={`What differs on ${item.label}`}
                                    placeholder="What differs? For example: amount differs, unsigned"
                                    maxLength={200}
                                    value={exceptions[item.key]}
                                    onChange={(e) => setExceptions({ ...exceptions, [item.key]: e.target.value })}
                                />
                            ) : (
                                item.exception && <p className="text-sm break-words text-destructive">Does not match: {item.exception}</p>
                            )}
                        </li>
                    ))}
                </ul>

                {canEdit && (
                    <Button type="button" variant={saved ? 'outline' : 'default'} disabled={busy || noteMissing || saved} onClick={save}>
                        <Check className="size-4" />{' '}
                        {busy
                            ? 'Saving…'
                            : saved
                              ? `Saved: ${flagged === 0 ? 'all papers match' : count(flagged)}`
                              : flagged === 0
                                ? 'All papers match'
                                : `Save ${count(flagged)}`}
                    </Button>
                )}
            </div>
        </SectionCard>
    );
}
