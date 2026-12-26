import { router } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Ban, Download, ExternalLink, Eye, FilePlus2, FolderOpen, RefreshCw, Trash2, X } from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import PoDocumentTypesPanel from '@/components/purchase-orders/po-document-types-panel';
import type { ChecklistData } from '@/components/purchase-orders/po-document-types-panel';
import PoDocumentUploadForm from '@/components/purchase-orders/po-document-upload-form';
import type { UploadType } from '@/components/purchase-orders/po-document-upload-form';
import PoFileContents from '@/components/purchase-orders/po-file-contents';
import { GOTO_EVENT, IDENTIFY_EVENT } from '@/components/purchase-orders/po-page-ranges';
import type { IdentifyRequest, SectionsData } from '@/components/purchase-orders/po-page-ranges';
import { orDash } from '@/components/purchase-orders/po-format';
import { Notice, SectionCard } from '@/components/section-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

// One line of the page index. page_from / page_to come from our own records (the scans have no text layer).
export type PoDocumentRow = {
    id: number;
    sort_order: number;
    type: string; // the label shown on screen
    type_key: string; // the stored string (step 4.2c), used by the type filter
    original_name: string;
    size_bytes: number;
    status: string;
    page_from: number | null;
    page_to: number | null;
    void_reason: string | null;
    late_reason: string | null;
    uploaded_by: string | null;
    uploaded_at: string | null;
    // Step 5.3: a file of a delivery (DR, OR, IAR ...). null = a file of the PO itself. Delivery files sit after the PO's
    // own files, grouped by delivery, and are managed on the delivery page: the PO-level buttons do not apply to them.
    delivery_id: number | null;
    delivery_iar: string | null;
    delivery_status: string | null;
};

// The combined PDF of the PO. "stale" = the documents changed but the last rebuild failed, so the viewer shows the previous version.
export type ConsolidatedInfo = {
    exists: boolean;
    pages: number | null;
    built_at: string | null;
    stale: boolean;
    error: string | null;
};

// The server decides every can_* flag (PurchaseOrderPolicy + PoDocumentRule); the page only draws what it is told.
export type PoDocumentsData = {
    can_upload: boolean;
    can_add_late: boolean;
    can_submit: boolean;
    can_remove: boolean;
    can_reorder: boolean;
    can_view: boolean; // the single original files (Admin, MMS Head, uploaders while the PO is open)
    can_view_consolidated: boolean;
    can_view_delivery_files: boolean; // the single original files of a delivery (step 5.3)
    can_void: boolean;
    can_replace: boolean;
    can_rebuild: boolean;
    locked_reason: string | null;
    accept: string;
    max_mb: string;
    max_files: number; // most files in one upload (step 4.2c)
    max_total_mb: number; // most MB in one upload
    types: UploadType[]; // what the upload form offers (stage "po" of the list in config/mms.php)
    checklist: ChecklistData; // information only, never blocks Submit
    consolidated: ConsolidatedInfo;
    rows: PoDocumentRow[];
    sections: SectionsData; // step 4.8d: what is inside each file (page marks per paper of the Procurement checklist)
};

// notIdentified = step 4.8e: names of the required papers with no pages and no file.
type Props = { poId: number; isDraft: boolean; isReturned: boolean; documents: PoDocumentsData; notIdentified?: string[] };

type Confirm = { kind: 'remove'; id: number } | null;

// "void" and "replace" both ask for a reason; "replace" also asks for the new file.
type Correction = { kind: 'void' | 'replace'; id: number; name: string } | null;

function formatSize(bytes: number): string {
    if (bytes >= 1024 * 1024) {
        return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
    }

    return `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

function pagesLabel(d: PoDocumentRow): string {
    if (d.page_from === null || d.page_to === null) {
        return '—';
    }

    return d.page_from === d.page_to ? `${d.page_from}` : `${d.page_from}–${d.page_to}`;
}

const MIN_REASON = 5;

// The "Go to page N" buttons of the page index. Set to false to remove them (the Pages column stays).
const SHOW_GO_TO_PAGE = true;

export default function PoDocumentsPanel({ poId, isDraft, isReturned, documents, notIdentified = [] }: Props) {
    // React state, all of it only for this tab:
    // - the upload form (types, files, errors) keeps its own state in PoDocumentUploadForm;
    // - "typeFilter" is the type picked in the filter ("all" = everything); it only narrows the page index, the combined PDF stays whole;
    // - "addTo" is the type whose "Add files" form is open (null = none);
    // - "viewerPage" is the page the combined PDF opens at (null = the first page); "viewerNonce" goes up on every "Go to page"
    //   click so the frame reloads even when the same page is clicked again (or the person scrolled inside the frame);
    //   "viewerSection" is the Combined PDF box, scrolled into view when a "Go to page" is clicked;
    // - "previewId" is one ORIGINAL file shown in a second frame (null = none; only for people who may open originals);
    // - "confirm" is the Remove button waiting for a second click ("Yes, remove");
    // - "correction" is the void / replace form that is open, with its reason and (for replace) the new file;
    // - "busy" blocks the buttons while a request runs; "actionError" is the server's message for a button.
    // (Submit to Reviewer is not here any more: it is the header button of the PO page, PoSubmitButton.)
    const [typeFilter, setTypeFilter] = useState('all');
    const [paperFilter, setPaperFilter] = useState('all'); // step 4.8d: show only the files that contain this paper
    const [addTo, setAddTo] = useState<string | null>(null);
    const [lateOpen, setLateOpen] = useState(false);
    // The real <input type="file"> of the replace form is hidden; the visible "Choose file" button clicks it through this ref.
    const replaceInput = useRef<HTMLInputElement>(null);
    const [viewerPage, setViewerPage] = useState<number | null>(null);
    const [viewerNonce, setViewerNonce] = useState(0);
    const viewerSection = useRef<HTMLElement>(null);
    const [previewId, setPreviewId] = useState<number | null>(null);
    const [confirm, setConfirm] = useState<Confirm>(null);
    const [correction, setCorrection] = useState<Correction>(null);
    const [reason, setReason] = useState('');
    const [replaceFile, setReplaceFile] = useState<File | null>(null);
    const [replaceKey, setReplaceKey] = useState(0);
    const [busy, setBusy] = useState(false);
    const [actionError, setActionError] = useState<string | null>(null);
    const [seenIds, setSeenIds] = useState<number[]>(documents.rows.map((row) => row.id));

    const base = `/purchase-orders/${poId}/documents`;
    const rows = documents.rows;

    // Step 4.8e: the last "Identify" click on the checklist. "nonce" goes up so the same paper can be asked for twice.
    const [identify, setIdentify] = useState<(IdentifyRequest & { nonce: number }) | null>(null);
    const uploadBox = useRef<HTMLDivElement>(null);

    useEffect(() => {
        function onIdentify(event: Event) {
            const detail = (event as CustomEvent<IdentifyRequest>).detail;

            // Show every file again, so the one asked for is on screen.
            setTypeFilter('all');
            setPaperFilter('all');
            setIdentify((last) => ({ ...detail, nonce: (last?.nonce ?? 0) + 1 }));

            if (detail.fileId === null) {
                uploadBox.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }

        window.addEventListener(IDENTIFY_EVENT, onIdentify);

        return () => window.removeEventListener(IDENTIFY_EVENT, onIdentify);
    }, []);

    // Step 4.8d: a "Go to page" button elsewhere on the page (a checklist line, a contents list) asks this panel to move the viewer.
    useEffect(() => {
        function onGoTo(event: Event) {
            const page = (event as CustomEvent<{ page: number }>).detail?.page;

            if (typeof page === 'number') {
                goToPage(page);
            }
        }

        window.addEventListener(GOTO_EVENT, onGoTo);

        return () => window.removeEventListener(GOTO_EVENT, onGoTo);
        // goToPage only uses state setters and a ref, so one listener for the life of the panel is enough.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // A returned PO: how many active files each type already has, so the upload form can suggest Replace.
    const existing: Record<string, number> = {};

    if (isReturned) {
        for (const row of rows) {
            if (row.status === 'active' && row.delivery_id === null) {
                existing[row.type_key] = (existing[row.type_key] ?? 0) + 1;
            }
        }
    }
    const { consolidated } = documents;

    // When new files show up in the list, open the combined PDF at the first page of the first new one so the person can check it at once.
    // (React allows this "adjust state while rendering" pattern when the data comes from props.)
    const known = new Set(seenIds);
    const added = rows.filter((row) => !known.has(row.id));

    if (added.length > 0 || rows.length !== seenIds.length) {
        setSeenIds(rows.map((row) => row.id));

        if (added.length > 0) {
            const first = added.find((row) => row.status === 'active' && row.page_from !== null);
            setViewerPage(first?.page_from ?? null);
        }
    }

    // The arrows move the PO's own files only (a delivery file's place follows its delivery, step 5.3).
    const activeIds = rows.filter((row) => row.status === 'active' && row.delivery_id === null).map((row) => row.id);

    // The type filter (step 4.2c). The count is the number of rows the list will show for that type.
    // A filter whose type has no rows any more (the last file was removed) falls back to "all".
    const typeCounts = new Map<string, { label: string; count: number }>();

    for (const row of rows) {
        typeCounts.set(row.type_key, { label: row.type, count: (typeCounts.get(row.type_key)?.count ?? 0) + 1 });
    }

    const typeOptions = [...typeCounts.entries()].sort((a, b) => a[1].label.localeCompare(b[1].label));
    const activeFilter = typeFilter !== 'all' && typeCounts.has(typeFilter) ? typeFilter : 'all';
    // Step 4.8d: the papers that have page marks, for the second filter.
    const sections = documents.sections;
    const paperOptions = Object.entries(sections.by_paper).map(([key, list]) => ({ key, label: list[0]?.label ?? key, files: new Set(list.map((entry) => entry.file_id)) }));
    const activePaper = paperFilter !== 'all' && paperOptions.some((option) => option.key === paperFilter) ? paperFilter : 'all';
    const paperFiles = paperOptions.find((option) => option.key === activePaper)?.files;
    const typeRows = activeFilter === 'all' ? rows : rows.filter((row) => row.type_key === activeFilter);
    const shownRows = paperFiles ? typeRows.filter((row) => paperFiles.has(row.id)) : typeRows;
    // The server moves a file past its neighbour in the WHOLE list, so with a filter on (neighbours hidden) the arrows are off.
    const reorderLocked = activeFilter !== 'all' || activePaper !== 'all';

    // Shared by every button that talks to the server. A server message for the button comes back as errors.form
    // (the void / replace form can also get errors.reason and errors.file).
    const visit = {
        preserveScroll: true,
        onStart: () => {
            setBusy(true);
            setActionError(null);
        },
        onError: (errors: Record<string, string>) =>
            setActionError(errors.form ?? errors.reason ?? errors.file ?? errors.direction ?? 'The action could not be completed.'),
        onSuccess: () => setConfirm(null),
        onFinish: () => setBusy(false),
    };

    // "Go to page N": reload the combined PDF at that page and bring the viewer into sight (it sits above the list).
    function goToPage(page: number | null) {
        if (page === null) {
            return;
        }

        setViewerPage(page);
        setViewerNonce((n) => n + 1);
        viewerSection.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    // Move a file. When the server has saved it and rebuilt the combined PDF, the viewer opens at the file's NEW first page,
    // so the change can be checked at once. No scrolling here: the person is working in the list.
    function move(d: PoDocumentRow, direction: 'up' | 'down') {
        router.post(`${base}/${d.id}/move`, { direction }, {
            ...visit,
            onSuccess: (page) => {
                visit.onSuccess();

                const next = (page.props as unknown as { purchaseOrder?: { documents?: PoDocumentsData } }).purchaseOrder?.documents?.rows.find(
                    (row) => row.id === d.id,
                );

                if (next?.page_from) {
                    setViewerPage(next.page_from);
                }
            },
        });
    }

    function closeCorrection() {
        setCorrection(null);
        setReason('');
        setReplaceFile(null);
        setReplaceKey((key) => key + 1);
    }

    function submitCorrection(event: FormEvent) {
        event.preventDefault();

        if (!correction || reason.trim().length < MIN_REASON) {
            return;
        }

        const done = {
            ...visit,
            onSuccess: () => {
                visit.onSuccess();
                closeCorrection();
            },
        };

        if (correction.kind === 'void') {
            router.post(`${base}/${correction.id}/void`, { reason: reason.trim() }, done);

            return;
        }

        if (!replaceFile) {
            return;
        }

        // The new file travels as a normal form upload, like the first upload.
        router.post(`${base}/${correction.id}/replace`, { reason: reason.trim(), file: replaceFile }, { ...done, forceFormData: true });
    }


    const canJump = SHOW_GO_TO_PAGE && documents.can_view_consolidated && consolidated.exists;
    const viewerUrl = `${base}/consolidated`;

    // The buttons of one row of the page index (same buttons and rules as before, only the place changed).
    function renderActions(d: PoDocumentRow) {
        const isActive = d.status === 'active';
        const confirmingRemove = confirm?.kind === 'remove' && confirm.id === d.id;

        // Step 5.3: a delivery's file offers only "Go to page" and "View". Void, replace, order and remove are on the delivery page.
        if (d.delivery_id !== null) {
            return (
                <div className="flex flex-wrap items-center gap-1">
                    {canJump && isActive && d.page_from !== null && (
                        <Button type="button" size="sm" variant="outline" onClick={() => goToPage(d.page_from)}>
                            Go to page {d.page_from}
                        </Button>
                    )}

                    {documents.can_view_delivery_files && (
                        <Button type="button" size="sm" variant={previewId === d.id ? 'default' : 'outline'} onClick={() => setPreviewId(previewId === d.id ? null : d.id)}>
                            <Eye className="size-4" /> {previewId === d.id ? 'Hide' : 'View'}
                        </Button>
                    )}
                </div>
            );
        }

        return (
            <div className="flex flex-wrap items-center gap-1">
                {canJump && isActive && d.page_from !== null && (
                    <Button type="button" size="sm" variant="outline" onClick={() => goToPage(d.page_from)}>
                        Go to page {d.page_from}
                    </Button>
                )}

                {documents.can_view && (
                    <Button type="button" size="sm" variant={previewId === d.id ? 'default' : 'outline'} onClick={() => setPreviewId(previewId === d.id ? null : d.id)}>
                        <Eye className="size-4" /> {previewId === d.id ? 'Hide' : 'View'}
                    </Button>
                )}

                {documents.can_reorder && isActive && (
                    <>
                        <Button
                            type="button"
                            size="icon"
                            variant="outline"
                            aria-label={`Move ${d.original_name} up`}
                            disabled={busy || reorderLocked || activeIds[0] === d.id}
                            onClick={() => move(d, 'up')}
                        >
                            <ArrowUp className="size-4" />
                        </Button>
                        <Button
                            type="button"
                            size="icon"
                            variant="outline"
                            aria-label={`Move ${d.original_name} down`}
                            disabled={busy || reorderLocked || activeIds[activeIds.length - 1] === d.id}
                            onClick={() => move(d, 'down')}
                        >
                            <ArrowDown className="size-4" />
                        </Button>
                    </>
                )}

                {documents.can_void && isActive && (
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={busy}
                        onClick={() => {
                            closeCorrection();
                            setCorrection({ kind: 'void', id: d.id, name: d.original_name });
                        }}
                    >
                        <Ban className="size-4" /> Void
                    </Button>
                )}

                {documents.can_replace && isActive && (
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={busy}
                        onClick={() => {
                            closeCorrection();
                            setCorrection({ kind: 'replace', id: d.id, name: d.original_name });
                        }}
                    >
                        <RefreshCw className="size-4" /> Replace
                    </Button>
                )}

                {documents.can_remove &&
                    (confirmingRemove ? (
                        <span className="flex flex-wrap items-center gap-1 text-sm">
                            Remove this file?
                            <Button type="button" size="sm" variant="destructive" disabled={busy} onClick={() => router.delete(`${base}/${d.id}`, visit)}>
                                Yes, remove
                            </Button>
                            <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => setConfirm(null)}>
                                Cancel
                            </Button>
                        </span>
                    ) : (
                        <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => setConfirm({ kind: 'remove', id: d.id })}>
                            <Trash2 className="size-4" /> Remove
                        </Button>
                    ))}
            </div>
        );
    }

    // The void / replace form. It opens INSIDE the row it belongs to, so the person never loses sight of which file it is about.
    function renderCorrectionForm(c: NonNullable<Correction>) {
        return (
            <form onSubmit={submitCorrection} className="space-y-3 rounded-lg border border-amber-500/40 bg-amber-500/10 p-4">
                <p className="min-w-0 break-words text-sm font-medium">
                    {c.kind === 'void' ? 'Void' : 'Replace'}: {c.name}
                </p>
                <p className="text-sm text-muted-foreground">
                    {c.kind === 'void'
                        ? 'The document stays on record with your reason, but its pages leave the combined PDF.'
                        : 'The old document stays on record with your reason, and the new file takes its place in the combined PDF.'}
                </p>
                <div className="space-y-1.5">
                    <Label htmlFor="po-doc-reason">Reason (required)</Label>
                    <textarea
                        id="po-doc-reason"
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                        maxLength={500}
                        rows={3}
                        className="w-full rounded-md border bg-background px-3 py-2 text-sm"
                        placeholder="For example: wrong supplier's invoice, scanned upside down, missing pages."
                    />
                </div>
                {c.kind === 'replace' && (
                    <div className="space-y-1.5">
                        <Label htmlFor="po-doc-replace-file">New file</Label>
                        <div className="flex flex-wrap items-center gap-3 rounded-md border-2 border-dashed p-3">
                            <Button type="button" variant="outline" onClick={() => replaceInput.current?.click()}>
                                <FolderOpen className="size-4" /> Choose file
                            </Button>
                            <span className="min-w-0 break-words text-sm text-muted-foreground">{replaceFile ? replaceFile.name : 'No file chosen'}</span>
                        </div>
                        <input
                            ref={replaceInput}
                            key={replaceKey}
                            id="po-doc-replace-file"
                            type="file"
                            className="sr-only"
                            accept={documents.accept}
                            onChange={(e) => setReplaceFile(e.target.files?.[0] ?? null)}
                        />
                    </div>
                )}
                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        type="submit"
                        size="sm"
                        variant={c.kind === 'void' ? 'destructive' : 'default'}
                        disabled={busy || reason.trim().length < MIN_REASON || (c.kind === 'replace' && !replaceFile)}
                    >
                        {busy ? 'Working...' : c.kind === 'void' ? 'Void document' : 'Replace document'}
                    </Button>
                    <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={closeCorrection}>
                        Cancel
                    </Button>
                </div>
            </form>
        );
    }

    return (
        <div className="space-y-4 md:space-y-6">
            {documents.locked_reason && <p className="text-sm text-muted-foreground">{documents.locked_reason}</p>}

            {/* A late paper is the exception on a verified PO, so its form stays closed until asked for. */}
            {documents.can_add_late && !lateOpen && (
                <Button type="button" size="sm" variant="outline" onClick={() => setLateOpen(true)}>
                    <FilePlus2 className="size-4" /> Add a late paper
                </Button>
            )}

            {(documents.can_upload || (documents.can_add_late && lateOpen)) && (
                <div ref={uploadBox}>
                    <PoDocumentUploadForm
                        poId={poId}
                        types={documents.types}
                        accept={documents.accept}
                        maxMb={documents.max_mb}
                        maxFiles={documents.max_files}
                        maxTotalMb={documents.max_total_mb}
                        isDraft={isDraft}
                        existing={existing}
                        papers={documents.sections.lines}
                        filedPapers={Object.keys(documents.sections.by_paper)}
                        preset={identify && identify.fileId === null ? identify : null}
                        late={documents.can_add_late}
                        onDone={() => setLateOpen(false)}
                        onCancel={documents.can_add_late ? () => setLateOpen(false) : undefined}
                    />
                </div>
            )}

            {notIdentified.length > 0 && (
                <Notice tone="danger">
                    {notIdentified.length} required {notIdentified.length === 1 ? 'paper is' : 'papers are'} not identified yet: {notIdentified.join('; ')}. Upload the file, or mark its pages with
                    "Mark what is inside".
                </Notice>
            )}

            {actionError && <Notice tone="danger">{actionError}</Notice>}

            {/* 1. Document types: the checklist (sample list) and the type filter. Information only; Submit never waits for it. */}
            <PoDocumentTypesPanel
                checklist={documents.checklist}
                activeFilter={activeFilter}
                onFilter={(key) => setTypeFilter(activeFilter === key ? 'all' : key)}
                canAdd={documents.can_upload}
                onAddFiles={(key) => setAddTo(key)}
            />

            {/* "Add files" of one type: the same form with one row and the type fixed. */}
            {addTo && documents.can_upload && (
                <PoDocumentUploadForm
                    key={addTo}
                    poId={poId}
                    types={documents.types}
                    accept={documents.accept}
                    maxMb={documents.max_mb}
                    maxFiles={documents.max_files}
                    maxTotalMb={documents.max_total_mb}
                    isDraft={isDraft}
                    existing={existing}
                    lockedType={addTo}
                    onDone={() => setAddTo(null)}
                    onCancel={() => setAddTo(null)}
                />
            )}

            {/* The documents changed but the last rebuild failed. Said to everyone, because the Reviewer must not trust an out-of-date PDF. */}
            {consolidated.stale && (
                <div className="space-y-2 rounded-xl border border-amber-500/40 bg-amber-500/10 p-4 text-sm">
                    <p className="font-medium">The combined PDF is out of date</p>
                    <p className="text-muted-foreground">
                        The documents were changed, but the combined PDF could not be rebuilt
                        {consolidated.error ? ` (${consolidated.error.replace(/\.$/, '')})` : ''}. The viewer at the bottom shows the previous version
                        {consolidated.built_at ? `, built on ${consolidated.built_at}` : ''}. The page numbers in the index follow the latest files.
                    </p>
                    {documents.can_rebuild && (
                        <Button type="button" size="sm" disabled={busy} onClick={() => router.post(`${base}/rebuild`, {}, visit)}>
                            <RefreshCw className="size-4" /> {busy ? 'Rebuilding...' : 'Rebuild combined PDF'}
                        </Button>
                    )}
                </div>
            )}

            {/* 2. Page index. Each document is one card; its original file, and the void / replace form, open INSIDE that card. */}
            <SectionCard
                title="Page index"
                description={rows.length > 0 ? `${rows.length} ${rows.length === 1 ? 'document' : 'documents'}, in page order of the combined PDF.` : 'Every uploaded document with its page numbers.'}
                actions={
                    typeOptions.length > 0 && (
                        <div className="flex items-center gap-2">
                            <Label htmlFor="po-doc-type-filter" className="text-sm">
                                Show
                            </Label>
                            <select
                                id="po-doc-type-filter"
                                value={activeFilter}
                                onChange={(e) => setTypeFilter(e.target.value)}
                                className="rounded-md border bg-background px-3 py-1.5 text-sm"
                            >
                                <option value="all">All documents ({rows.length})</option>
                                {typeOptions.map(([key, entry]) => (
                                    <option key={key} value={key}>
                                        {entry.label} ({entry.count})
                                    </option>
                                ))}
                            </select>
                            {paperOptions.length > 0 && (
                                <>
                                    <Label htmlFor="po-doc-paper-filter" className="text-sm">
                                        Paper
                                    </Label>
                                    <select
                                        id="po-doc-paper-filter"
                                        value={activePaper}
                                        onChange={(e) => setPaperFilter(e.target.value)}
                                        className="rounded-md border bg-background px-3 py-1.5 text-sm"
                                    >
                                        <option value="all">All papers</option>
                                        {paperOptions.map((option) => (
                                            <option key={option.key} value={option.key}>
                                                {option.label}
                                            </option>
                                        ))}
                                    </select>
                                </>
                            )}
                        </div>
                    )
                }
            >
                {reorderLocked && documents.can_reorder && (
                    <p className="text-sm text-muted-foreground">A filter is on. Show all documents to change the order.</p>
                )}

                {shownRows.length === 0 ? (
                    <p className="rounded-lg border border-dashed px-3 py-6 text-center text-sm text-muted-foreground">No documents uploaded yet.</p>
                ) : (
                    <ol className="space-y-3">
                        {shownRows.map((d) => {
                            const isOpen = (d.delivery_id === null ? documents.can_view : documents.can_view_delivery_files) && previewId === d.id;
                            const isCorrecting = correction?.id === d.id;
                            const pages = pagesLabel(d);

                            return (
                                <li key={d.id} className={`space-y-3 rounded-lg border bg-background p-3 ${isOpen ? 'border-primary/60' : ''}`}>
                                    <div className="flex flex-wrap items-start gap-3">
                                        <div className="min-w-14 rounded-md bg-muted px-2 py-1 text-center text-xs font-medium tabular-nums">
                                            <span className="block text-muted-foreground">{d.page_from !== null && d.page_from !== d.page_to ? 'Pages' : 'Page'}</span>
                                            {pages}
                                        </div>
                                        <div className="min-w-0 flex-1">
                                            <p className="break-words text-sm font-medium">{d.original_name}</p>
                                            <div className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1">
                                                <Badge variant="secondary">{d.type}</Badge>
                                                <span className="text-sm text-foreground/80">
                                                    {formatSize(d.size_bytes)} · {orDash(d.uploaded_by)} · {orDash(d.uploaded_at)}
                                                </span>
                                            </div>
                                            {d.delivery_id !== null && (
                                                <p className="text-xs text-muted-foreground">Delivery IAR {orDash(d.delivery_iar)}{d.delivery_status === 'voided' ? ' (voided)' : ''}</p>
                                            )}
                                            {d.late_reason && (
                                                <p className="mt-2 break-words rounded-md border border-amber-500/40 bg-amber-500/10 px-2 py-1 text-sm">
                                                    <span className="font-semibold">Added after verification:</span> {d.late_reason}
                                                </p>
                                            )}
                                            {d.void_reason && (
                                                <p className="mt-2 break-words rounded-md border border-destructive/40 bg-destructive/10 px-2 py-1 text-sm text-destructive">
                                                    <span className="font-semibold">Void reason:</span> {d.void_reason}
                                                </p>
                                            )}
                                        </div>
                                        {d.status === 'void' ? <Badge variant="outline">Void</Badge> : <Badge variant="secondary">Active</Badge>}
                                    </div>

                                    <div className="border-t pt-3">{renderActions(d)}</div>

                                    {(() => {
                                        const file = sections.files.find((entry) => entry.id === d.id);

                                        return d.status === 'active' && d.delivery_id === null && file ? (
                                            <div className="border-t pt-3">
                                                <PoFileContents poId={poId} file={file} sections={sections} focus={identify?.fileId === d.id ? identify : null} />
                                            </div>
                                        ) : null;
                                    })()}

                                    {isCorrecting && correction && renderCorrectionForm(correction)}

                                    {isOpen && (
                                        <div className="space-y-2 border-t pt-3">
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <p className="text-sm font-medium">Original file</p>
                                                <div className="flex flex-wrap gap-2">
                                                    <Button asChild size="sm" variant="outline">
                                                        <a href={`${base}/${d.id}/file`} target="_blank" rel="noopener noreferrer">
                                                            <ExternalLink className="size-4" /> Open in new tab
                                                        </a>
                                                    </Button>
                                                    <Button type="button" size="sm" variant="ghost" onClick={() => setPreviewId(null)}>
                                                        <X className="size-4" /> Close
                                                    </Button>
                                                </div>
                                            </div>
                                            <iframe
                                                key={d.id}
                                                src={`${base}/${d.id}/file`}
                                                title={`Original file ${d.original_name}`}
                                                className="h-[70vh] w-full rounded-md border bg-muted"
                                            />
                                        </div>
                                    )}
                                </li>
                            );
                        })}
                    </ol>
                )}
            </SectionCard>

            {/* 3. The combined PDF, last: every active document, in page order. "Go to page N" scrolls down to it. */}
            {documents.can_view_consolidated && (
                <SectionCard
                    sectionRef={viewerSection}
                    title={
                        <>
                            Combined PDF
                            {viewerPage !== null && viewerPage > 1 && <span className="ml-2 text-sm font-normal text-muted-foreground">opened at page {viewerPage}</span>}
                        </>
                    }
                    description={
                        consolidated.exists
                            ? `${consolidated.pages ?? 0} ${consolidated.pages === 1 ? 'page' : 'pages'}${consolidated.built_at ? ` · built ${consolidated.built_at}` : ''}`
                            : 'Every active document in page order.'
                    }
                    actions={
                        consolidated.exists && (
                            <>
                                <Button asChild size="sm" variant="outline">
                                    <a href={viewerUrl} target="_blank" rel="noopener noreferrer">
                                        <ExternalLink className="size-4" /> Open in new tab
                                    </a>
                                </Button>
                                <Button asChild size="sm" variant="outline">
                                    <a href={`${viewerUrl}?download=1`}>
                                        <Download className="size-4" /> Download
                                    </a>
                                </Button>
                                {documents.can_rebuild && !consolidated.stale && (
                                    <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => router.post(`${base}/rebuild`, {}, visit)}>
                                        <RefreshCw className="size-4" /> Rebuild
                                    </Button>
                                )}
                            </>
                        )
                    }
                >
                    {consolidated.exists ? (
                        <>
                            <iframe
                                key={`${consolidated.built_at ?? 'none'}-${viewerPage ?? 1}-${viewerNonce}`}
                                src={`${viewerUrl}#page=${viewerPage ?? 1}&view=FitH`}
                                title="Combined PDF of all documents"
                                className="h-[75vh] w-full rounded-md border bg-muted"
                            />
                            <p className="text-xs text-muted-foreground">If your phone shows only the first page here, use Open in new tab.</p>
                        </>
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            {rows.some((row) => row.status === 'active') ? 'The combined PDF is not built yet.' : 'No documents uploaded yet.'}
                        </p>
                    )}
                </SectionCard>
            )}

            {/* Hint only. The Submit to Reviewer button is in the page header (PoSubmitButton), on every tab. */}
            {documents.can_submit && (
                <Notice tone="info">
                    Ready to send this PO to the PO Reviewer? Check the combined PDF above, then use Submit to Reviewer at the top of the page. After you submit,
                    the PO becomes Uploaded and a file can no longer be removed (a wrong document is voided with a reason).
                </Notice>
            )}
        </div>
    );
}
