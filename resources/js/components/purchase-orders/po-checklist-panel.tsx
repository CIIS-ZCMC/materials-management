import { router } from '@inertiajs/react';
import { ChevronDown, Save } from 'lucide-react';
import { useState } from 'react';
import type { KeyboardEvent } from 'react';
import { Notice } from '@/components/section-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { goToCombinedPage, identifyPaper } from '@/components/purchase-orders/po-page-ranges';
import type { PaperContent, SectionsData } from '@/components/purchase-orders/po-page-ranges';
import { cn } from '@/lib/utils';

// Step 4.8b: the supplier papers checklist of a PO. Who may mark, and the reason rule, are decided on the server.
// Step 4.8c: the list is the Procurement checklist (left half of the office form); a person may pick another form; one Remarks box.

type Item = {
    key: string;
    label: string;
    required: boolean;
    state: 'ok' | 'missing' | 'na' | null;
    note: string | null;
    by: string | null;
    changed_by_reviewer: boolean;
    from_pages: boolean;
    not_identified: boolean;
    updated_since_review: boolean;
    reason: string | null;
};

export type PoChecklistData = {
    form: {
        key: string;
        label: string;
        title: string;
        form_no: string | null;
        footnote: string | null;
        mode: string | null;
        fallback: boolean;
        chosen: boolean;
        why: string;
        options: { key: string; label: string }[];
    };
    remarks: string | null;
    hidden_marks: number;
    sample: boolean;
    items: Item[];
    can_edit: boolean;
    side: 'procurement' | 'reviewer' | null;
    needs_reason: boolean;
    required_total: number;
    required_marked: number;
    missing: number;
    not_identified: string[];
    gate: boolean;
    labels: { ok: string; missing: string; na: string };
    updated: number;
};

type Mark = { state: string; note: string };

// The words come from the server (config mms.checklist_labels); "missing" is the stored value behind "With Comments".
const CHOICES = [
    { value: 'ok', on: 'border-green-600 bg-green-600 text-white' },
    { value: 'missing', on: 'border-destructive bg-destructive text-white' },
    { value: 'na', on: 'border-foreground bg-foreground text-background' },
] as const;

export default function PoChecklistPanel({ poId, checklist, sections, canUpload = false }: { poId: number; checklist: PoChecklistData; sections?: SectionsData; canUpload?: boolean }) {
    // Step 4.8e: files whose page boxes can take a paper, and the row whose Identify choices are open.
    const markable = sections?.can_edit ? sections.files.filter((file) => !file.single && file.pages >= 2) : [];
    const [identifying, setIdentifying] = useState<string | null>(null);
    const unknown = checklist.not_identified.length;
    const complete = checklist.required_marked === checklist.required_total;
    // Open at once only where it sits in a side column (wide screens); on narrower screens it starts as a closed bar.
    const [open, setOpen] = useState(() => checklist.can_edit && !complete && typeof window !== 'undefined' && window.matchMedia('(min-width: 1280px)').matches);
    const [noteOpen, setNoteOpen] = useState<Record<string, boolean>>({});
    // Only what the person changed and has not saved yet.
    const [edits, setEdits] = useState<Record<string, Mark>>({});
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    // Step 4.8c: a form picked in the dropdown waits for a click on "Change form" (and a reason after Verified).
    const [pickedForm, setPickedForm] = useState<string | null>(null);
    const [formReason, setFormReason] = useState('');
    const [remarks, setRemarks] = useState<string | null>(null);
    const [remarksReason, setRemarksReason] = useState('');
    const currentForm = checklist.form.chosen ? checklist.form.key : 'auto';
    const remarksValue = remarks ?? checklist.remarks ?? '';
    const remarksChanged = remarks !== null && remarks.trim() !== (checklist.remarks ?? '').trim();

    function put(path: string, data: Record<string, string | null>, done: () => void) {
        router.put(`/purchase-orders/${poId}/checklist/${path}`, data, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                setBusy(true);
                setError(null);
            },
            onSuccess: done,
            onError: (errors: Record<string, string>) => setError(Object.values(errors)[0] ?? 'This could not be saved.'),
            onFinish: () => setBusy(false),
        });
    }

    // Step 4.8d: "mark the papers found in the bundle as OK" (only papers that have pages and no mark yet; never a block).
    const [foundReason, setFoundReason] = useState('');
    const wouldMark = sections?.would_mark ?? 0;

    function markFound() {
        router.post(`/purchase-orders/${poId}/checklist/found`, { reason: foundReason.trim() }, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                setBusy(true);
                setError(null);
            },
            onSuccess: () => setFoundReason(''),
            onError: (errors: Record<string, string>) => setError(Object.values(errors)[0] ?? 'This could not be saved.'),
            onFinish: () => setBusy(false),
        });
    }

    // Go-to buttons of one paper: one per range (a paper may sit in two places).
    function goToButtons(entries: PaperContent[] | undefined) {
        const jumps = (entries ?? []).filter((entry) => entry.combined_from !== null);

        if (jumps.length === 0) {
            return null;
        }

        return (
            <div className="flex flex-wrap items-center gap-1">
                {jumps.map((entry, index) => (
                    <Button key={`${entry.file_id}-${entry.from}-${index}`} type="button" size="sm" variant="outline" onClick={() => goToCombinedPage(entry.combined_from)}>
                        Go to page {entry.combined_from}
                    </Button>
                ))}
            </div>
        );
    }

    const stored = (item: Item): Mark => ({ state: item.state ?? '', note: item.note ?? '' });
    const markOf = (item: Item): Mark => edits[item.key] ?? stored(item);
    const changed = checklist.items.filter((item) => {
        const mark = markOf(item);

        return mark.state !== '' && (mark.state !== stored(item).state || mark.note !== stored(item).note);
    });

    // Step 4.8i: marks that still need their comment; Save waits for them.
    const noComment = changed.filter((item) => markOf(item).state === 'missing' && markOf(item).note.trim() === '');

    function set(item: Item, patch: Partial<Mark>) {
        setEdits((current) => ({ ...current, [item.key]: { ...(current[item.key] ?? stored(item)), ...patch } }));
    }

    function fillRest(required: boolean, state: 'ok' | 'na') {
        checklist.items.filter((item) => item.required === required && markOf(item).state === '').forEach((item) => set(item, { state }));
    }

    // Enter in a box saves. After Verified a reason is needed first, so Enter moves to the reason box instead.
    function enterToSave(event: KeyboardEvent<HTMLInputElement>) {
        if (event.key !== 'Enter' || busy || changed.length === 0 || noComment.length > 0) {
            return;
        }

        event.preventDefault();

        if (checklist.needs_reason && reason.trim() === '') {
            document.getElementById('po-checklist-reason')?.focus();

            return;
        }

        save();
    }

    function save() {
        router.put(
            `/purchase-orders/${poId}/checklist`,
            { items: changed.map((item) => ({ key: item.key, state: markOf(item).state, note: markOf(item).note.trim() || null })), reason: reason.trim() || null },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => {
                    setBusy(true);
                    setError(null);
                },
                onSuccess: () => {
                    setEdits({});
                    setReason('');
                    setNoteOpen({});
                },
                onError: (errors: Record<string, string>) => setError(Object.values(errors)[0] ?? 'The checklist could not be saved.'),
                onFinish: () => setBusy(false),
            },
        );
    }

    return (
        <section className="rounded-xl border bg-card shadow-sm">
            <button type="button" aria-expanded={open} onClick={() => setOpen(!open)} className="flex w-full items-center justify-between gap-3 p-4 text-left">
                <span className="min-w-0">
                    <span className="block font-semibold">Supplier papers checklist</span>
                    <span className="block text-sm text-muted-foreground">
                        {checklist.required_marked} of {checklist.required_total} required marked
                        {checklist.missing > 0 ? `, ${checklist.missing} ${checklist.labels.missing.toLowerCase()}` : ''}
                        {checklist.updated > 0 ? `, ${checklist.updated} updated since the Reviewer's mark` : ''}
                    </span>
                    {unknown > 0 && (
                        <span className="block text-sm font-medium text-destructive">
                            {unknown} required {unknown === 1 ? 'paper' : 'papers'} not identified yet
                        </span>
                    )}
                </span>
                <ChevronDown className={cn('size-5 shrink-0 transition-transform', open && 'rotate-180')} />
            </button>

            {open && (
                <div className="space-y-3 border-t p-4">
                    <div className="space-y-1">
                        <p className="text-sm font-medium break-words">{checklist.form.title}</p>
                        <p className="text-xs text-muted-foreground">
                            {checklist.form.why}
                            {checklist.form.form_no ? ` Form ${checklist.form.form_no}.` : ''}
                        </p>
                    </div>
                    {checklist.can_edit && (
                        <div className="space-y-2 rounded-lg border border-dashed p-3">
                            <Label htmlFor="po-checklist-form" className="text-xs">
                                Use another form
                            </Label>
                            <select
                                id="po-checklist-form"
                                disabled={busy}
                                value={pickedForm ?? currentForm}
                                onChange={(e) => setPickedForm(e.target.value === currentForm ? null : e.target.value)}
                                className="border-input h-9 w-full rounded-md border bg-background px-2 text-sm"
                            >
                                <option value="auto">Automatic (by mode of procurement and PO date)</option>
                                {checklist.form.options.map((option) => (
                                    <option key={option.key} value={option.key}>
                                        {option.label}
                                    </option>
                                ))}
                            </select>
                            {pickedForm !== null && (
                                <div className="space-y-2">
                                    <p className="text-xs text-muted-foreground">
                                        Marks on papers that are in both forms stay. Marked papers that are not in the new form are hidden, not deleted; they come back if you switch back.
                                    </p>
                                    {checklist.needs_reason && (
                                        <Input aria-label="Why does the form change?" placeholder="Why does the form change? (required)" maxLength={500} value={formReason} onChange={(e) => setFormReason(e.target.value)} />
                                    )}
                                    <div className="flex gap-2">
                                        <Button
                                            type="button"
                                            size="sm"
                                            disabled={busy || (checklist.needs_reason && formReason.trim() === '')}
                                            onClick={() =>
                                                put('choice', { form: pickedForm, reason: formReason.trim() || null }, () => {
                                                    setPickedForm(null);
                                                    setFormReason('');
                                                })
                                            }
                                        >
                                            Change form
                                        </Button>
                                        <Button type="button" size="sm" variant="outline" onClick={() => setPickedForm(null)}>
                                            Cancel
                                        </Button>
                                    </div>
                                </div>
                            )}
                        </div>
                    )}
                    {checklist.hidden_marks > 0 && (
                        <Notice tone="info">
                            {checklist.hidden_marks} marked paper(s) from another form are hidden. They come back if you switch back to that form.
                        </Notice>
                    )}
                    {checklist.sample && <Notice tone="info">The lists were read from the office forms; which papers are required is pending MMS confirmation.</Notice>}
                    {error && <Notice tone="danger">{error}</Notice>}

                    {checklist.can_edit && (
                        <div className="flex flex-wrap gap-2">
                            <Button type="button" size="sm" variant="outline" onClick={() => fillRest(true, 'ok')}>
                                Mark unmarked required as OK
                            </Button>
                            <Button type="button" size="sm" variant="outline" onClick={() => fillRest(false, 'na')}>
                                Mark unmarked optional as N/A
                            </Button>
                        </div>
                    )}

                    {checklist.can_edit && wouldMark > 0 && (
                        <div className="space-y-2 rounded-lg border bg-muted/30 p-3 text-sm">
                            <p>
                                {wouldMark} {wouldMark === 1 ? 'paper has' : 'papers have'} pages marked in the bundle and no mark here yet.
                            </p>
                            {checklist.needs_reason && (
                                <input
                                    value={foundReason}
                                    onChange={(e) => setFoundReason(e.target.value)}
                                    maxLength={500}
                                    placeholder="Reason (this PO is already verified)"
                                    aria-label="Reason"
                                    className="h-9 w-full rounded-md border bg-background px-2"
                                />
                            )}
                            <Button type="button" size="sm" variant="outline" disabled={busy || (checklist.needs_reason && foundReason.trim().length < 5)} onClick={markFound}>
                                Mark the papers found in the bundle as OK
                            </Button>
                        </div>
                    )}

                    <ul className="space-y-2">
                        {checklist.items.map((item) => {
                            const mark = markOf(item);

                            return (
                                <li key={item.key} className={cn('space-y-2 rounded-lg border bg-background p-3', item.not_identified && 'border-destructive/70')}>
                                    {checklist.labels.missing === 'Missing' && mark.state === 'missing' && (sections?.by_paper[item.key]?.length ?? 0) > 0 && (
                                        <p className="text-xs text-amber-700 dark:text-amber-400">Marked Missing, but pages are marked for it in the bundle.</p>
                                    )}
                                    <div className="flex flex-wrap items-start justify-between gap-2">
                                        <p className="min-w-0 flex-1 basis-56 text-sm break-words">
                                            {item.label}
                                            <span className="ml-1 text-xs text-muted-foreground">{item.required ? '(required)' : '(if applicable)'}</span>
                                        </p>
                                        <div role="group" aria-label={item.label} className="flex gap-1">
                                            {CHOICES.map((choice) => (
                                                <button
                                                    key={choice.value}
                                                    type="button"
                                                    aria-pressed={mark.state === choice.value}
                                                    disabled={!checklist.can_edit || busy}
                                                    onClick={() => set(item, { state: choice.value })}
                                                    className={cn('rounded-md border px-3 py-1 text-sm disabled:opacity-60', mark.state === choice.value && choice.on)}
                                                >
                                                    {checklist.labels[choice.value]}
                                                </button>
                                            ))}
                                        </div>
                                    </div>
                                    {(item.by || item.from_pages || item.changed_by_reviewer || item.updated_since_review) && (
                                        <p className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                            {item.from_pages && <Badge variant="secondary">From page marks</Badge>}
                                            {item.changed_by_reviewer && <Badge variant="secondary">Changed by the Reviewer</Badge>}
                                            {item.updated_since_review && <Badge variant="secondary">Updated since review</Badge>}
                                            {item.by && <span>Marked by {item.by}</span>}
                                        </p>
                                    )}
                                    {goToButtons(sections?.by_paper[item.key])}
                                    {item.not_identified && (
                                        <div className="space-y-2">
                                            <p className="flex flex-wrap items-center gap-2 text-sm text-destructive">
                                                <span className="size-2 rounded-full bg-destructive" aria-hidden />
                                                Not identified yet
                                                {(markable.length > 0 || canUpload) && identifying !== item.key && (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() => {
                                                            // With nothing to mark, the only way is to upload: go there at once.
                                                            if (markable.length === 0) {
                                                                identifyPaper({ paper: item.key, fileId: null });
                                                            } else {
                                                                setIdentifying(item.key);
                                                            }
                                                        }}
                                                    >
                                                        Identify
                                                    </Button>
                                                )}
                                            </p>
                                            {identifying === item.key && (
                                                <div className="flex flex-wrap gap-2">
                                                    {markable.map((file) => (
                                                        <Button
                                                            key={file.id}
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            className="h-auto max-w-full py-1 whitespace-normal"
                                                            onClick={() => {
                                                                identifyPaper({ paper: item.key, fileId: file.id });
                                                                setIdentifying(null);
                                                            }}
                                                        >
                                                            It is in {markable.length === 1 ? 'the uploaded PDF' : file.name}
                                                        </Button>
                                                    ))}
                                                    {canUpload && (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            onClick={() => {
                                                                identifyPaper({ paper: item.key, fileId: null });
                                                                setIdentifying(null);
                                                            }}
                                                        >
                                                            Upload its own file
                                                        </Button>
                                                    )}
                                                    <Button type="button" size="sm" variant="ghost" onClick={() => setIdentifying(null)}>
                                                        Cancel
                                                    </Button>
                                                </div>
                                            )}
                                        </div>
                                    )}
                                    {item.reason && (
                                        <p className="rounded-md border border-amber-500/40 bg-amber-500/10 px-2 py-1.5 text-sm break-words">
                                            <span className="font-medium">Changed after verification:</span> {item.reason}
                                        </p>
                                    )}
                                    {checklist.can_edit ? (
                                        noteOpen[item.key] || (mark.state === 'missing' && (item.note ?? '') === '') ? (
                                            <Input aria-label={`Note for ${item.label}`} placeholder={mark.state === 'missing' ? 'What is wrong? (required)' : 'Note (optional)'} maxLength={500} autoFocus={noteOpen[item.key] || mark.state === 'missing'} value={mark.note} onChange={(e) => set(item, { note: e.target.value })} onKeyDown={enterToSave} />
                                        ) : mark.note !== '' ? (
                                            // A saved (or typed) note reads as text; Edit turns it back into a box.
                                            <p className="flex items-start justify-between gap-2 rounded-md bg-muted/50 px-2 py-1.5 text-sm">
                                                <span className="min-w-0 break-words">Note: {mark.note}</span>
                                                <button type="button" className="shrink-0 text-xs text-muted-foreground underline" onClick={() => setNoteOpen({ ...noteOpen, [item.key]: true })}>
                                                    Edit
                                                </button>
                                            </p>
                                        ) : (
                                            <button type="button" className="text-xs text-muted-foreground underline" onClick={() => setNoteOpen({ ...noteOpen, [item.key]: true })}>
                                                + Add a note
                                            </button>
                                        )
                                    ) : (
                                        item.note && <p className="rounded-md bg-muted/50 px-2 py-1.5 text-sm break-words">Note: {item.note}</p>
                                    )}
                                </li>
                            );
                        })}
                    </ul>

                    <div className="space-y-2 rounded-lg border bg-background p-3">
                        <Label htmlFor="po-checklist-remarks">Remarks</Label>
                        {checklist.can_edit ? (
                            <>
                                <textarea
                                    id="po-checklist-remarks"
                                    rows={3}
                                    maxLength={1000}
                                    disabled={busy}
                                    value={remarksValue}
                                    onChange={(e) => setRemarks(e.target.value)}
                                    className="border-input w-full rounded-md border bg-background px-3 py-2 text-sm"
                                />
                                {remarksChanged && (
                                    <div className="space-y-2">
                                        {checklist.needs_reason && (
                                            <Input aria-label="Why do the remarks change?" placeholder="Why do the remarks change? (required)" maxLength={500} value={remarksReason} onChange={(e) => setRemarksReason(e.target.value)} />
                                        )}
                                        <Button
                                            type="button"
                                            size="sm"
                                            disabled={busy || (checklist.needs_reason && remarksReason.trim() === '')}
                                            onClick={() =>
                                                put('remarks', { remarks: remarksValue.trim() || null, reason: remarksReason.trim() || null }, () => {
                                                    setRemarks(null);
                                                    setRemarksReason('');
                                                })
                                            }
                                        >
                                            Save remarks
                                        </Button>
                                    </div>
                                )}
                            </>
                        ) : (
                            <p className="text-sm break-words">{checklist.remarks ?? <span className="text-muted-foreground">No remarks.</span>}</p>
                        )}
                    </div>
                    {checklist.form.footnote && <p className="text-xs text-muted-foreground">{checklist.form.footnote}</p>}

                    {checklist.can_edit && (
                        <div className="sticky bottom-0 space-y-2 border-t bg-card py-3">
                            {checklist.needs_reason && changed.length > 0 && (
                                <div className="space-y-1.5">
                                    <Label htmlFor="po-checklist-reason">Why does the checklist change? (required)</Label>
                                    <Input id="po-checklist-reason" maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} onKeyDown={enterToSave} />
                                </div>
                            )}
                            {noComment.length > 0 && (
                                <p className="text-sm text-destructive">
                                    Write what is wrong for: {noComment.map((item) => item.label).join('; ')}
                                </p>
                            )}
                            <Button type="button" disabled={busy || changed.length === 0 || noComment.length > 0} onClick={save}>
                                <Save className="size-4" /> {busy ? 'Saving...' : `Save checklist${changed.length > 0 ? ` (${changed.length})` : ''}`}
                            </Button>
                        </div>
                    )}
                </div>
            )}
        </section>
    );
}
