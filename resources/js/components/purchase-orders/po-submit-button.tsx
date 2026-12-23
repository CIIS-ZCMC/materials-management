import { router } from '@inertiajs/react';
import { ChevronDown, CircleAlert, Send } from 'lucide-react';
import { useState } from 'react';
import ConfirmDialog from '@/components/admin/confirm-dialog';
import type { ConsolidatedInfo } from '@/components/purchase-orders/po-documents-panel';
import { Button } from '@/components/ui/button';

type Props = {
    poId: number;
    // documents.can_submit from the server: permission AND the PO is a draft AND it has at least one active document.
    canSubmit: boolean;
    consolidated: ConsolidatedInfo;
    checklistNote: string | null;
    // Step 4.8e part 5: required papers that stop Submit (empty when the gate is off).
    blockedPapers?: string[];
};

// A greyed-out Submit button with a small red chip beside it. The chip opens the list of papers as a floating box,
// so the page header stays on one line. <details> is plain HTML: it opens and closes on click.
export function SubmitBlocked({ papers }: { papers: string[] }) {
    const count = `${papers.length} ${papers.length === 1 ? 'paper' : 'papers'} to identify`;

    return (
        <div className="flex items-center gap-2">
            <details className="group relative">
                <summary className="flex h-8 cursor-pointer list-none items-center gap-1.5 rounded-md border border-destructive/40 bg-destructive/10 px-3 text-sm font-medium text-destructive [&::-webkit-details-marker]:hidden">
                    <CircleAlert className="size-4" /> {count}
                    <ChevronDown className="size-4 transition-transform group-open:rotate-180" />
                </summary>
                <div className="absolute top-full right-0 z-50 mt-2 w-[min(24rem,80vw)] rounded-md border bg-popover p-3 text-left text-sm text-popover-foreground shadow-lg">
                    <p className="font-medium">Identify these before you submit:</p>
                    <ul className="mt-2 max-h-64 list-disc space-y-1 overflow-y-auto pl-5">
                        {papers.map((paper) => (
                            <li key={paper}>{paper}</li>
                        ))}
                    </ul>
                </div>
            </details>
            <Button type="button" size="sm" disabled>
                <Send className="size-4" /> Submit to Reviewer
            </Button>
        </div>
    );
}

export default function PoSubmitButton({ poId, canSubmit, consolidated, checklistNote, blockedPapers = [] }: Props) {
    // React state: "open" = the confirmation modal, "busy" = the request is running, "error" = the server's message.
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    if (!canSubmit) {
        return null;
    }

    if (blockedPapers.length > 0) {
        return <SubmitBlocked papers={blockedPapers} />;
    }

    const pagesText =
        consolidated.exists && consolidated.pages !== null
            ? `The combined PDF has ${consolidated.pages} ${consolidated.pages === 1 ? 'page' : 'pages'}.`
            : 'The combined PDF is not built yet.';
    const staleText = consolidated.stale ? ' It is out of date (the last rebuild failed), so that count is from the previous version.' : '';

    function submit() {
        setOpen(false);

        router.post(
            `/purchase-orders/${poId}/documents/submit`,
            {},
            {
                preserveScroll: true,
                onStart: () => {
                    setBusy(true);
                    setError(null);
                },
                onError: (errors: Record<string, string>) => setError(errors.form ?? 'The PO could not be submitted.'),
                onFinish: () => setBusy(false),
            },
        );
    }

    return (
        <>
            <Button type="button" size="sm" disabled={busy} onClick={() => setOpen(true)}>
                <Send className="size-4" /> {busy ? 'Submitting...' : 'Submit to Reviewer'}
            </Button>

            {/* basis-full: the message takes its own line under the header buttons */}
            {error && <p className="basis-full text-right text-sm text-destructive">{error}</p>}

            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title="Submit this PO to the PO Reviewer?"
                description={`${pagesText}${staleText} Check the combined PDF on the Documents tab first. After you submit, the PO becomes Uploaded and a file can no longer be removed (a wrong document is voided with a reason).${checklistNote ? ` ${checklistNote}` : ''}`}
                confirmLabel="Submit to Reviewer"
                onConfirm={submit}
            />
        </>
    );
}
