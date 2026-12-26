import { router } from '@inertiajs/react';
import { ChevronDown, ListChecks } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { formatRanges, gapsText, goToCombinedPage, mergeRanges, pagesOf, parseRanges } from '@/components/purchase-orders/po-page-ranges';
import type { Range, SectionFile, SectionsData } from '@/components/purchase-orders/po-page-ranges';

// Step 4.8d: what is inside ONE file. A Contents list ("Notice of Award: pages 3 to 4", with Go-to buttons) and, for people who
// may mark, the editor: one "Pages" box per line of the Procurement checklist. Information only: the PDF is never changed and a
// paper with pages and no mark yet is marked OK on the checklist by the server (step 4.8e). The server checks every rule again.

const MIN_REASON = 5;

// A file with more papers than this starts with its contents folded, so the page stays short.
const OPEN_UP_TO = 8;

function pageRange(from: number, to: number) {
    return from === to ? `${from}` : `${from}\u2013${to}`;
}

// "Business Permit (for an expired permit, ...)": the long explanation is shown smaller, so the paper's name stands out.
function splitLabel(label: string): [string, string] {
    const match = /^(.*?)\s*(\([^()]{20,}\))(.*)$/.exec(label);

    return match ? [`${match[1]}${match[3]}`, match[2]] : [label, ''];
}

// "focus" comes from the checklist's Identify button: open the editor and put the cursor in that paper's box.
export default function PoFileContents({ poId, file, sections, focus = null }: { poId: number; file: SectionFile; sections: SectionsData; focus?: { paper: string; nonce: number } | null }) {
    const [open, setOpen] = useState(false);
    const [listOpen, setListOpen] = useState<boolean | null>(null); // null = not clicked yet
    const [picked, setPicked] = useState<string | null>(null); // "Change paper" of a single-paper file
    const [text, setText] = useState<Record<string, string>>({});
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const value = (key: string) => text[key] ?? file.texts[key] ?? '';

    const nonce = focus?.nonce;

    useEffect(() => {
        if (!focus || file.single) {
            return;
        }

        setOpen(true);
        // Wait until the editor is drawn.
        const timer = window.setTimeout(() => {
            const box = document.getElementById(`pages-${file.id}-${focus.paper}`);
            box?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            box?.focus({ preventScroll: true });
        }, 100);

        return () => window.clearTimeout(timer);
        // Only a new click on Identify (a new nonce) should do this.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [nonce]);

    // Pages covered by what is typed now (a box with a typo counts as empty until it is fixed).
    const typed: Range[] = [];
    const bad: Record<string, boolean> = {};

    sections.lines.forEach((line) => {
        const ranges = parseRanges(value(line.key));

        if (ranges === null) {
            bad[line.key] = true;
        } else {
            typed.push(...ranges);
        }
    });

    // Marks of a paper that is not in the editor (another form, or a line marked N/A) stay as they are.
    const lineKeys = new Set(sections.lines.map((line) => line.key));
    file.sections.filter((s) => !lineKeys.has(s.paper_key)).forEach((s) => typed.push([s.from, s.to]));
    // Live checks while typing (the server checks the same rules again on Save): a page given to two papers of this file,
    // and a page beyond the last page of the file. Marks of papers not in the editor still count as taken.
    type Claim = { key: string; label: string; pages: Set<number> };
    const claims: Claim[] = sections.lines.map((line) => ({ key: line.key, label: line.label, pages: new Set(pagesOf(parseRanges(value(line.key)) ?? [])) }));
    const hidden = new Map<string, Claim>();

    file.sections
        .filter((s) => !lineKeys.has(s.paper_key))
        .forEach((s) => {
            const claim = hidden.get(s.paper_key) ?? { key: `hidden:${s.paper_key}`, label: s.label, pages: new Set<number>() };
            pagesOf([[s.from, s.to]]).forEach((page) => claim.pages.add(page));
            hidden.set(s.paper_key, claim);
        });

    const everyClaim = [...claims, ...hidden.values()];
    const problem: Record<string, string> = {};

    claims.forEach((claim) => {
        const notes: string[] = [];

        everyClaim.forEach((other) => {
            if (other.key === claim.key) {
                return;
            }

            const shared = Array.from(claim.pages)
                .filter((page) => other.pages.has(page))
                .sort((a, b) => a - b);

            if (shared.length > 0) {
                const text = formatRanges(mergeRanges(shared.map((page): Range => [page, page])));
                notes.push(`${shared.length === 1 ? 'Page' : 'Pages'} ${text} ${shared.length === 1 ? 'is' : 'are'} also in "${other.label}".`);
            }
        });

        const top = Math.max(0, ...Array.from(claim.pages));

        if (file.pages > 0 && top > file.pages) {
            notes.push(`This file has only ${file.pages} pages.`);
        }

        if (notes.length > 0) {
            problem[claim.key] = notes.join(' ');
        }
    });

    const left = gapsText(typed, file.pages);
    const changed = sections.lines.some((line) => formatRanges(parseRanges(value(line.key)) ?? []) !== (file.texts[line.key] ?? ''));
    const anyBad = Object.keys(bad).length > 0 || Object.keys(problem).length > 0;
    const needsReason = sections.needs_reason && reason.trim().length < MIN_REASON;

    function preview(key: string) {
        const first = parseRanges(value(key))?.[0];

        if (first && file.combined_from !== null) {
            goToCombinedPage(file.combined_from + first[0] - 1);
        }
    }

    function save() {
        const pages: Record<string, string> = {};
        sections.lines.forEach((line) => {
            pages[line.key] = value(line.key);
        });
        put(pages);
    }

    // "Change paper": take every page off the old paper and give it to the new one, in one save.
    function changePaper() {
        if (picked === null) {
            return;
        }

        const all = file.pages > 1 ? `1-${file.pages}` : '1';
        put(file.paper_key ? { [file.paper_key]: '', [picked]: all } : { [picked]: all });
    }

    function put(pages: Record<string, string>) {
        router.put(`/purchase-orders/${poId}/documents/${file.id}/sections`, { pages, reason: reason.trim() }, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                setBusy(true);
                setErrors({});
            },
            onSuccess: () => {
                setOpen(false);
                setText({});
                setReason('');
                setPicked(null);
            },
            onError: (e: Record<string, string>) => setErrors(e),
            onFinish: () => setBusy(false),
        });
    }

    const contents = file.sections;
    const paperCount = new Set(contents.map((s) => s.paper_key)).size;
    const showList = listOpen ?? contents.length <= OPEN_UP_TO;

    if (file.single) {
        const current = contents[0];

        return (
            <div className="space-y-2 text-sm">
                <div className="flex flex-wrap items-center gap-2">
                    <span className="min-w-0 break-words">
                        <span className="font-medium">Paper:</span> {current?.label ?? 'not chosen'}
                    </span>
                    {current && current.combined_from !== null && (
                        <Button type="button" size="sm" variant="outline" onClick={() => goToCombinedPage(current.combined_from)}>
                            Go to page {current.combined_from}
                        </Button>
                    )}
                </div>
                {sections.can_edit && (
                    <div className="flex flex-wrap items-center gap-2">
                        <Label htmlFor={`paper-${file.id}`} className="font-normal text-muted-foreground">
                            Change paper
                        </Label>
                        <select
                            id={`paper-${file.id}`}
                            value={picked ?? file.paper_key ?? ''}
                            disabled={busy}
                            onChange={(e) => setPicked(e.target.value === file.paper_key ? null : e.target.value)}
                            className="h-9 max-w-full rounded-md border bg-background px-2"
                        >
                            {!sections.lines.some((line) => line.key === file.paper_key) && <option value={file.paper_key ?? ''}>{current?.label ?? 'Choose...'}</option>}
                            {sections.lines.map((line) => (
                                <option key={line.key} value={line.key}>
                                    {line.label}
                                </option>
                            ))}
                        </select>
                        {picked !== null && (
                            <>
                                {sections.needs_reason && (
                                    <input
                                        value={reason}
                                        onChange={(e) => setReason(e.target.value)}
                                        maxLength={500}
                                        placeholder="Reason (this PO is already verified)"
                                        aria-label="Reason"
                                        className="h-9 min-w-0 flex-1 basis-48 rounded-md border bg-background px-2"
                                    />
                                )}
                                <Button type="button" size="sm" disabled={busy || needsReason} onClick={changePaper}>
                                    {busy ? 'Saving...' : 'Save'}
                                </Button>
                                <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => setPicked(null)}>
                                    Cancel
                                </Button>
                            </>
                        )}
                    </div>
                )}
                {Object.values(errors)[0] && <p className="text-xs text-destructive">{Object.values(errors)[0]}</p>}
            </div>
        );
    }

    return (
        <div className="space-y-2 text-sm">
            {contents.length > 0 && (
                <div className="rounded-lg border">
                    <button
                        type="button"
                        aria-expanded={showList}
                        onClick={() => setListOpen(!showList)}
                        className="flex w-full items-center justify-between gap-2 rounded-lg px-3 py-2 text-left hover:bg-muted/50"
                    >
                        <span className="font-medium">
                            Inside this file <span className="font-normal text-muted-foreground">· {paperCount} {paperCount === 1 ? 'paper' : 'papers'}</span>
                        </span>
                        <span className="flex shrink-0 items-center gap-1 text-muted-foreground">
                            {showList ? 'Hide' : 'Show'}
                            <ChevronDown className={`size-4 transition-transform ${showList ? 'rotate-180' : ''}`} />
                        </span>
                    </button>
                    {showList && (
                        <ul className="divide-y border-t">
                            {contents.map((s, index) => {
                                // The numbers of the combined PDF (the same as the page badges); the file's own numbers when there is no PDF yet.
                                const from = s.combined_from ?? s.from;
                                const to = from + (s.to - s.from);
                                const [name, detail] = splitLabel(s.label);
                                const row = (
                                    <>
                                        <span className="w-24 shrink-0 rounded-md border bg-background px-2 py-0.5 text-center text-xs font-medium tabular-nums">
                                            {from === to ? 'Page' : 'Pages'} {pageRange(from, to)}
                                        </span>
                                        <span className="min-w-0 flex-1 break-words">
                                            {name}
                                            {detail && <span className="block text-xs text-muted-foreground">{detail}</span>}
                                        </span>
                                    </>
                                );

                                return (
                                    <li key={`${s.paper_key}-${s.from}-${index}`}>
                                        {s.combined_from !== null ? (
                                            <button type="button" title={`Go to page ${from}`} onClick={() => goToCombinedPage(s.combined_from)} className="flex w-full items-start gap-3 px-3 py-1.5 text-left hover:bg-muted/60">
                                                {row}
                                            </button>
                                        ) : (
                                            <div className="flex items-start gap-3 px-3 py-1.5">{row}</div>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                    {showList && contents.some((s) => s.combined_from !== null) && <p className="border-t px-3 py-1.5 text-xs text-muted-foreground">Click a line to open that page in the combined PDF.</p>}
                    {sections.stale && <p className="border-t px-3 py-1.5 text-xs text-amber-700 dark:text-amber-400">The combined PDF is out of date, so these page numbers may be off.</p>}
                </div>
            )}

            {sections.can_edit &&
                !open &&
                (contents.length === 0 ? (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-primary/40 bg-primary/10 p-3">
                        <div className="min-w-0 flex-1 basis-60">
                            <p className="font-medium">Mark what is inside this file</p>
                            <p className="text-muted-foreground">
                                {file.hint ? `This file has ${file.pages} pages. ` : ''}Say which pages are which paper, so the Reviewer and the DV Team can jump straight to them.
                            </p>
                        </div>
                        <Button type="button" size="sm" onClick={() => setOpen(true)}>
                            <ListChecks className="size-4" /> Mark what is inside
                        </Button>
                    </div>
                ) : (
                    <div className="flex flex-wrap items-center gap-2">
                        <Button type="button" size="sm" variant="outline" onClick={() => setOpen(true)}>
                            <ListChecks className="size-4" /> Change what is inside
                        </Button>
                    </div>
                ))}

            {open && (
                <div className="space-y-3 rounded-lg border bg-muted/30 p-3">
                    <p className="font-medium">What is inside {file.name}?</p>
                    <p className="text-muted-foreground">
                        Type the pages of each paper, for example 4-6 or 2, 9-10. The papers do not have to be in the same order as the checklist, and a paper may be in two places. Leave a paper empty if it is not in this file. A paper you give pages to is marked OK on the checklist, unless it already has a mark.
                    </p>

                    <ul className="space-y-2">
                        {sections.lines.map((line) => (
                            <li key={line.key} className="flex flex-wrap items-start gap-2">
                                <Label htmlFor={`pages-${file.id}-${line.key}`} className="min-w-0 flex-1 basis-56 pt-2 font-normal break-words">
                                    {line.label}
                                </Label>
                                {/* A fixed width, so a red note wraps under the box instead of pushing it sideways. */}
                                <div className="w-56 max-w-full space-y-1">
                                    <div className="flex items-center gap-1">
                                        <input
                                            id={`pages-${file.id}-${line.key}`}
                                            value={value(line.key)}
                                            onChange={(e) => setText({ ...text, [line.key]: e.target.value })}
                                            disabled={busy}
                                            inputMode="text"
                                            placeholder="Pages"
                                            aria-invalid={bad[line.key] || !!problem[line.key] || !!errors[`pages.${line.key}`]}
                                            className="h-9 w-32 rounded-md border bg-background px-2"
                                        />
                                        {file.combined_from !== null && (
                                            <Button type="button" size="sm" variant="ghost" disabled={!parseRanges(value(line.key))?.length} onClick={() => preview(line.key)}>
                                                Preview
                                            </Button>
                                        )}
                                    </div>
                                    {bad[line.key] && <p className="text-xs text-destructive">Use pages like 4-6 or 2, 9-10.</p>}
                                    {problem[line.key] && (
                                        <p role="alert" className="text-xs text-destructive">
                                            {problem[line.key]}
                                        </p>
                                    )}
                                    {errors[`pages.${line.key}`] && <p className="text-xs text-destructive">{errors[`pages.${line.key}`]}</p>}
                                </div>
                            </li>
                        ))}
                    </ul>

                    <p aria-live="polite" className={left === '' ? 'text-green-700 dark:text-green-400' : 'text-muted-foreground'}>
                        {left === '' ? 'Every page is marked.' : `Pages not marked yet: ${left}`}
                    </p>

                    {sections.needs_reason && (
                        <div className="space-y-1.5">
                            <Label htmlFor={`pages-reason-${file.id}`}>Reason (this PO is already verified)</Label>
                            <input
                                id={`pages-reason-${file.id}`}
                                value={reason}
                                onChange={(e) => setReason(e.target.value)}
                                maxLength={500}
                                className="h-9 w-full rounded-md border bg-background px-2"
                            />
                            {errors.reason && <p className="text-xs text-destructive">{errors.reason}</p>}
                        </div>
                    )}
                    {errors.form && <p className="text-xs text-destructive">{errors.form}</p>}

                    <div className="flex flex-wrap items-center gap-2">
                        <Button type="button" size="sm" disabled={busy || anyBad || !changed || needsReason} onClick={save}>
                            {busy ? 'Saving...' : 'Save'}
                        </Button>
                        <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => { setOpen(false); setText({}); setErrors({}); }}>
                            Cancel
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}
