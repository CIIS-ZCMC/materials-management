<?php

namespace App\Support;

/**
 * "Your next step": the ONE place that says what the person looking at a PO should do next. A pure function of the PO status and a
 * list of facts (what the person may do and what already exists), so it needs no database and is easy to test. The PO controller
 * gathers the facts from data the page already has; React only draws the result.
 *
 * It returns the single most useful step for THIS person, or null when there is nothing for them to do (or the PO is closed).
 *   tone "action" = the person can do something now (the banner is green and the target tab gets a dot);
 *   tone "wait"   = nothing to do, but it says who has the PO now (grey banner, no dot).
 * Hiding or showing is for convenience only: the Policies and Rules still protect every action.
 *
 * Order matters when a person holds several jobs: for a verified PO the most advanced step (DV: payment, receipt, handover, reopen, send, finish; then payment review, then property,
 * then delivery documents, then the delivery itself) wins.
 *
 * Facts for a PO (all optional, missing = false/null/0):
 *   po_id, po_number, is_uploader (po.upload-files), is_reviewer (po.review), can_upload, can_submit, has_documents,
 *   can_verify, can_escalate, can_send_back, can_edit,
 *   (step 4.8b) checklist_left (required papers not marked), checklist_updated (changed since the Reviewer's mark),
 *   (step 4.8a-2) return_needs (list: "details", "documents"; empty = not said),
 *   progress (not_delivered|partial|full|null), can_encode, can_upload_delivery_docs, can_update_items,
 *   active_deliveries (not voided), deliveries_to_upload / first_to_upload_id (For uploading, a required file missing),
 *   deliveries_to_complete / first_to_complete_id (For uploading, every required file there: only "Mark complete" is left),
 *   deliveries_awaiting_items / first_awaiting_items_id (Documents complete, no delivered quantity entered yet),
 *   property_pending, can_property,
 *   can_review_payment, payment_can_start, eligible_deliveries, review_id, review_ready, can_prepare_dv, dv_id, dv_status, dv_printed,
 *   (step 7.3b, the Finance steps of the DV) can_handover (dv.forward), can_receive_dv (finance.receive), can_disburse_dv (finance.mark-disbursed),
 *   dv_handovers (how many handovers are recorded), dv_return_reason (Finance's remark on a returned DV)
 *   (step 8.1a, Flow A) termination_stage (stage of the OPEN termination request: received|verified|for_approval|approved|null),
 *   can_initiate_termination (cancel.initiate), can_decide_termination (TerminationRule::canDecide, cancel.finalize)
 *   (step 8.3b, Flow C) access_locked (the PO is locked after the grace period), can_reopen_access (po.reopen)
 *   (step 8.1b) termination_stage also with_legal; termination_has_notice (an active Notice of Termination is on the open request)
 *   (step 8.2a, Flow B) can_notify_replacement (replacement.notify), replacement_needs_notice (open replacement requests that still wait for
 *   the advance notice), replacement_needs_letter (notice requested, no active Advance Notice Letter yet)
 *   (step 8.2b) can_pull_out_replacement (replacement.pullout-form), can_receive_replacement (replacement.receive), replacement_needs_pull_out,
 *   replacement_needs_retrieved, replacement_needs_received (open requests waiting at that step)
 *
 * THE ORDER OF THE WORK (the flow strip of the PO page): delivery -> delivery documents complete -> delivered quantities updated
 * (PO Reviewer) -> property documents (Inventory Team) -> payment review -> DV (draft, send) -> handover (Messenger) -> receipt and payment (Finance). So "Start a payment review" is only suggested when no
 * property line is pending; until then the payment person is told to wait.
 *
 * NOTE payment_can_start only says the person MAY press "Payment review" (the PO is verified); it does not say a delivery is ready.
 * eligible_deliveries (documents complete, quantities entered, not on an open review) must be above zero.
 *
 * Facts for ONE delivery (forDelivery): status (for_uploading|complete|voided), can_upload, can_complete, missing (list of file names),
 *   can_update_items, has_items (an active delivered-quantity row exists), handles_documents (delivery.upload-docs or delivery.encode),
 *   property_pending (lines of this delivery still pending), can_property, iar_number.
 */
final class NextStepRule
{
    /**
     * @param  array<string, mixed>  $f
     * @return array{key: string, title: string, message: string, tone: string, tab: string|null, href: string|null, cta: string|null}|null
     */
    public static function resolve(string $status, array $f): ?array
    {
        return match ($status) {
            'draft' => self::draft($f),
            'uploaded' => self::uploaded($f),
            'escalated' => self::escalated($f),
            'verified' => self::verified($f),
            'for_termination_approval' => self::forTerminationApproval($f),
            'for_termination' => self::forTermination($f),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $f */
    private static function draft(array $f): ?array
    {
        if (self::on($f, 'can_upload') && ! self::on($f, 'has_documents')) {
            return self::action(
                'upload_bundle',
                'Upload the PO Bundle',
                'Add the signed PO and its attachments on the Documents tab, as one PDF or one file per paper. Then submit the PO to the PO Reviewer.',
                tab: 'documents',
            );
        }

        // Step 4.8e part 5: with the gate on, identifying the papers comes before Submit.
        if (self::on($f, 'can_submit') && self::on($f, 'papers_gate') && (int) ($f['not_identified'] ?? 0) > 0) {
            return self::action(
                'identify_papers',
                'Identify the required papers',
                'You can submit when every required paper is identified.'.self::checklistHint($f),
                tab: 'documents',
            );
        }

        if (self::on($f, 'can_submit')) {
            return self::action(
                'submit',
                'Submit the PO to the Reviewer',
                'The files are uploaded. Check the combined PDF on the Documents tab, then press Submit to Reviewer at the top of the page.'.self::checklistHint($f),
                tab: 'documents',
            );
        }

        return null;
    }

    /** @param  array<string, mixed>  $f */
    private static function uploaded(array $f): ?array
    {
        if (self::on($f, 'can_verify') || self::on($f, 'can_escalate')) {
            return self::action(
                'review',
                'Review this PO',
                'Check the PO details against the combined PDF on the Documents tab. Press Verify if they match, or Send back to Procurement with a reason if something is wrong.'.self::reviewHint($f),
                tab: 'documents',
            );
        }

        if (self::on($f, 'is_uploader')) {
            return self::wait('waiting_reviewer', 'With the PO Reviewer', 'This PO was submitted. Nothing to do until the PO Reviewer verifies it or sends it back.');
        }

        return null;
    }

    /** @param  array<string, mixed>  $f */
    private static function escalated(array $f): ?array
    {
        if (self::on($f, 'can_send_back') || self::on($f, 'can_edit')) {
            $needs = (array) ($f['return_needs'] ?? []);
            // Step 4.8i: the Reviewer ticked papers; they are listed in the "Returned to Procurement" box.
            $listed = (int) ($f['return_papers'] ?? 0) > 0 ? ' The papers to fix are listed below.' : '';
            $documents = in_array('documents', $needs, true);
            $details = in_array('details', $needs, true);
            $edit = isset($f['po_id']) ? '/purchase-orders/'.$f['po_id'].'/edit' : null;

            if ($documents && ! $details) {
                return self::action(
                    'fix_escalation',
                    'Fix the documents',
                    'A file is wrong or missing (see the reason below). On the Documents tab, use Replace for a wrong file or upload the missing one, then press Submit to Reviewer.'.$listed.self::checklistHint($f),
                    tab: 'documents',
                );
            }

            [$title, $message] = match (true) {
                $details && $documents => ['Correct the details and the documents', 'Correct the PO with Edit, then fix the files on the Documents tab (Replace a wrong one, upload a missing one). Then press Submit to Reviewer.'],
                $details => ['Correct the PO details', 'The details need correcting (see the reason below). Correct them with Edit, then press Submit to Reviewer.'],
                default => ['Correct the returned PO', 'The PO Reviewer sent this PO back (see the reason below). Correct it with Edit or on the Documents tab, then press Submit to Reviewer.'],
            };

            return self::action('fix_escalation', $title, $message.$listed.self::checklistHint($f), tab: $documents ? 'documents' : null, href: $edit, cta: 'Edit the PO');
        }

        if (self::on($f, 'is_uploader') || self::on($f, 'can_verify')) {
            return self::wait('waiting_procurement', 'With Procurement', 'This PO was sent back. Procurement is correcting it and will submit it to the PO Reviewer again.');
        }

        return null;
    }

    /** @param  array<string, mixed>  $f */
    private static function verified(array $f): ?array
    {
        // Step 8.1a: an open termination request comes first for the people who handle it (cancel.initiate). Everyone else keeps their
        // normal step: the PO is still Verified and deliveries continue until the request is sent for approval.
        if (($step = self::terminationSteps($f)) !== null) {
            return $step;
        }

        // Step 8.2a: an open replacement request waits for its advance notice or its letter (replacement.notify holders only).
        if (($step = self::replacementSteps($f)) !== null) {
            return $step;
        }

        // Furthest along first: the DV (from Finance's payment back to the draft), then the payment review.
        if (self::filled($f, 'dv_id') && ($step = self::forDv($f)) !== null) {
            return $step;
        }

        // A DV already exists for the review: the review is finished business (never "Generate the DV" again). Past the draft, the
        // DV is with Finance, so the DV Processor only gets a notice of who has it.
        if (self::filled($f, 'dv_id') && (self::on($f, 'can_prepare_dv') || self::on($f, 'can_review_payment'))) {
            $dvStatus = $f['dv_status'] ?? null;

            if ($dvStatus === 'for_finance_processing') {
                return self::wait('with_finance', 'With Finance', 'The DV was sent to Finance processing. Nothing to do until Finance confirms receipt. If Finance returns it, you will be asked to reopen it.');
            }

            if ($dvStatus === 'received_by_finance') {
                return self::wait('with_cashier', 'With the Cashier', 'Finance received the DV. Nothing to do until the payment is made or the DV is returned.');
            }
        }

        if (self::on($f, 'can_review_payment') && self::filled($f, 'review_id') && ! self::filled($f, 'dv_id')) {
            $ready = self::on($f, 'review_ready');

            return self::action(
                $ready ? 'generate_dv' : 'continue_review',
                $ready ? 'Generate the DV' : 'Continue the payment review',
                $ready
                    ? 'The payment review passes its checks. Open it and press Generate DV.'
                    : 'A payment review is open. Check the papers against the Procurement checklist, mark the supplier checklist and clear the failing checks.',
                href: '/payment-reviews/'.$f['review_id'],
                cta: $ready ? 'Open the review' : 'Open the payment review',
            );
        }

        $propertyPending = (int) ($f['property_pending'] ?? 0);

        if (self::on($f, 'can_property') && $propertyPending > 0) {
            return self::action(
                'property',
                'Property documents are waiting',
                $propertyPending === 1
                    ? '1 delivered line still needs its equipment decision or its PAR, Sub-PAR or ICS.'
                    : "{$propertyPending} delivered lines still need their equipment decision or their PAR, Sub-PAR or ICS.",
                href: '/property-documents?tab=pending&search='.rawurlencode((string) ($f['po_number'] ?? '')),
                cta: 'Open Property documents',
            );
        }

        // The payment review comes AFTER the property documents: nothing to start while a property line is still pending.
        $eligible = (int) ($f['eligible_deliveries'] ?? 0);
        $paymentPerson = self::on($f, 'can_review_payment') && self::on($f, 'payment_can_start') && $eligible > 0;

        if ($paymentPerson && $propertyPending === 0) {
            return self::action(
                'start_review',
                'Start a payment review',
                ($eligible === 1 ? '1 delivery of this PO has complete documents and is' : "{$eligible} deliveries of this PO have complete documents and are")
                    .' ready for a payment review. Press Payment review at the top of the page, or the button here.',
                href: self::filled($f, 'po_id') ? '/payment-reviews/create?purchase_order='.$f['po_id'] : null,
                cta: 'Start the payment review',
            );
        }

        if ($paymentPerson) {
            return self::wait(
                'waiting_property',
                'Waiting for the property documents',
                'The Inventory Team still has to finish the equipment decisions and the PAR, Sub-PAR or ICS. The payment review comes after that.',
            );
        }

        return self::lockedSteps($f);
    }

    /** Step 8.3c: offered in place of the waiting-for-delivery steps; other work (documents, property, DV) comes first. */
    private static function requestOr(array $f, ?array $step): ?array
    {
        $replaceable = ['update_items', 'record_delivery', 'waiting_delivery', 'waiting_more'];

        if (! self::on($f, 'can_request_termination') || ($step !== null && ! in_array($step['key'], $replaceable, true))) {
            return $step;
        }

        return self::action(
            'request_termination',
            'Request a Notice to Terminate',
            'This PO is past its grace period and not fully delivered. Press Request Notice to Terminate above, or wait if the delivery is on its way.',
        );
    }

    /**
     * Step 8.3b: while the PO is locked after the grace period the Head of MMS (po.reopen) is asked to reopen it, and the people who
     * would record a delivery or enter delivered quantities are told it is locked. Documents are never locked, so a document step
     * (upload, mark complete) still shows as usual.
     *
     * @param  array<string, mixed>  $f
     */
    private static function lockedSteps(array $f): ?array
    {
        if (! self::on($f, 'access_locked')) {
            return self::requestOr($f, self::deliverySteps($f));
        }

        if (self::on($f, 'can_reopen_access')) {
            return self::action(
                'reopen_access',
                'Reopen this PO',
                'This PO is past its grace period and not fully delivered, so it refuses new deliveries. Press Reopen PO in the box above and give a reason to let MMS record deliveries again.',
            );
        }

        $step = self::deliverySteps($f);
        $request = self::requestOr($f, $step);

        if ($request !== $step) {
            return $request;
        }

        if ($step === null || in_array($step['key'], ['update_items', 'record_delivery', 'waiting_delivery', 'waiting_more'], true)) {
            $involved = self::on($f, 'can_encode') || self::on($f, 'can_update_items') || self::on($f, 'is_reviewer') || self::on($f, 'can_upload_delivery_docs');

            return $involved
                ? self::wait('po_locked', 'Locked after the grace period', 'This PO is past its grace period and not fully delivered, so no new delivery or delivered quantity can be recorded. The Head of MMS can reopen it.')
                : $step;
        }

        return $step;
    }

    /**
     * Step 8.1a: a verified PO with an open termination request that is not sent yet: verify it, then send it for approval.
     *
     * @param  array<string, mixed>  $f
     */
    private static function terminationSteps(array $f): ?array
    {
        if (! self::on($f, 'can_initiate_termination')) {
            return null;
        }

        return match ($f['termination_stage'] ?? null) {
            'received' => self::action(
                'verify_termination',
                'Verify the termination request',
                'An end-user asked for this PO to be terminated. Check the report or supporting information on the Termination tab, then press Verify.',
                tab: 'termination',
            ),
            'verified' => self::action(
                'send_termination',
                'Send the termination request for approval',
                'The request is verified. Press Send for approval on the Termination tab. The PO then waits for the approving authority and stops accepting deliveries.',
                tab: 'termination',
            ),
            default => null,
        };
    }

    /**
     * Steps 8.2a and 8.2b: Flow B. replacement.notify holders are asked to request the advance notice, then to upload the Advance
     * Notice Letter; replacement.pullout-form holders to complete the Pull-Out Form; replacement.receive holders to record that the
     * supplier retrieved the item, then that the replacement arrived. Only for a verified PO (like the termination steps); on other
     * statuses the Replacements tab still shows the work.
     *
     * @param  array<string, mixed>  $f
     */
    private static function replacementSteps(array $f): ?array
    {
        if (self::on($f, 'can_notify_replacement') && (int) ($f['replacement_needs_notice'] ?? 0) > 0) {
            return self::action(
                'request_advance_notice',
                'Request the advance notice for the replacement',
                'Delivered items must be replaced. Press Request advance notice on the Replacements tab so the supplier is notified from OMCC.',
                tab: 'replacements',
            );
        }

        if (self::on($f, 'can_notify_replacement') && (int) ($f['replacement_needs_letter'] ?? 0) > 0) {
            return self::action(
                'upload_advance_letter',
                'Upload the Advance Notice Letter',
                'The advance notice was requested. Upload the Advance Notice Letter from OMCC on the Replacements tab.',
                tab: 'replacements',
            );
        }

        if (self::on($f, 'can_pull_out_replacement') && (int) ($f['replacement_needs_pull_out'] ?? 0) > 0) {
            return self::action(
                'complete_pull_out',
                'Complete the Pull-Out Form',
                'The advance notice was requested. Complete the Pull-Out Form on the Replacements tab, print it and have it signed.',
                tab: 'replacements',
            );
        }

        if (self::on($f, 'can_receive_replacement') && (int) ($f['replacement_needs_retrieved'] ?? 0) > 0) {
            return self::action(
                'record_retrieved',
                'Record that the supplier retrieved the item',
                'Once the supplier takes the item back, record the date on the Replacements tab.',
                tab: 'replacements',
            );
        }

        if (self::on($f, 'can_receive_replacement') && (int) ($f['replacement_needs_received'] ?? 0) > 0) {
            return self::action(
                'record_received',
                'Record the replacement received',
                'The supplier has the item. When the replacement arrives, record the date and remarks on the Replacements tab.',
                tab: 'replacements',
            );
        }

        return null;
    }

    /**
     * Step 8.1b: the PO is "For termination" (the authority approved). A cancel.initiate holder sends it to Legal; then the
     * cancel.finalize holder uploads the Notice of Termination and finalizes. Nobody else gets a banner.
     *
     * @param  array<string, mixed>  $f
     */
    private static function forTermination(array $f): ?array
    {
        $stage = $f['termination_stage'] ?? null;

        if ($stage === 'approved' && self::on($f, 'can_initiate_termination')) {
            return self::action(
                'send_to_legal',
                'Send the request to the Legal Office',
                'The termination was approved. Press Send to Legal on the Termination tab to ask Legal for the Notice of Termination.',
                tab: 'termination',
            );
        }

        if ($stage !== 'with_legal') {
            return null;
        }

        if (self::on($f, 'can_decide_termination')) {
            return self::on($f, 'termination_has_notice')
                ? self::action(
                    'finalize_termination',
                    'Finalize the termination',
                    'The Notice of Termination is on file. Press Finalize on the Termination tab and choose Cancelled or Terminated, with the reason.',
                    tab: 'termination',
                )
                : self::action(
                    'upload_notice',
                    'Upload the Notice of Termination',
                    'The request is with the Legal Office. When the Notice of Termination arrives, upload it on the Termination tab. Then you can finalize.',
                    tab: 'termination',
                );
        }

        if (self::on($f, 'can_initiate_termination')) {
            return self::wait(
                'waiting_legal',
                'Waiting for the Legal Office',
                'The request was sent to Legal. Nothing to do until the Notice of Termination is uploaded and the termination is finalized.',
            );
        }

        return null;
    }

    /**
     * Step 8.1a: the PO waits for the approving authority (HOPE / Head of MMS / MCC). A cancel.finalize holder records the decision;
     * a cancel.initiate holder waits. Nobody else gets a banner (deliveries and payments are paused for them anyway).
     *
     * @param  array<string, mixed>  $f
     */
    private static function forTerminationApproval(array $f): ?array
    {
        if (self::on($f, 'can_decide_termination') && ($f['termination_stage'] ?? null) === 'for_approval') {
            return self::action(
                'record_termination_decision',
                "Record the approving authority's decision",
                'This PO was sent for termination approval. When the HOPE, the Head of MMS or the MCC decides, record the decision on the Termination tab: approved, or disapproved with the reason.',
                tab: 'termination',
            );
        }

        // Only when the PO really has a request waiting (a PO put in this status without one, e.g. by old dummy data, gets no banner).
        if (self::on($f, 'can_initiate_termination') && ($f['termination_stage'] ?? null) === 'for_approval') {
            return self::wait(
                'waiting_authority',
                'Waiting for the approving authority',
                'The termination request was sent for approval. Nothing to do until the decision is recorded. You can still withdraw the request on the Termination tab.',
            );
        }

        return null;
    }

    /**
     * The delivery side of a verified PO: documents (upload, then Mark complete), then the delivered quantities (PO Reviewer),
     * then the next delivery. A person only gets the steps that belong to their job.
     *
     * @param  array<string, mixed>  $f
     */
    private static function deliverySteps(array $f): ?array
    {
        $handlesDocs = self::on($f, 'can_upload_delivery_docs');
        $encoder = self::on($f, 'can_encode');
        $toComplete = (int) ($f['deliveries_to_complete'] ?? 0);
        $toUpload = (int) ($f['deliveries_to_upload'] ?? 0);
        $awaitingItems = (int) ($f['deliveries_awaiting_items'] ?? 0);
        // People who work on the PO before and after the delivery (Procurement, the PO Reviewer): they get "waiting" notices only.
        $staff = self::on($f, 'can_update_items') || self::on($f, 'is_uploader') || self::on($f, 'is_reviewer');

        if ($handlesDocs && $toComplete > 0) {
            return self::action(
                'mark_complete',
                'Review the documents and mark the delivery complete',
                $toComplete === 1
                    ? 'Every required file of a delivery is uploaded. Open it, check the files, then press Mark complete.'
                    : "Every required file of {$toComplete} deliveries is uploaded. Open each one, check the files, then press Mark complete.",
                tab: 'deliveries',
                href: $toComplete === 1 && self::filled($f, 'first_to_complete_id') ? '/deliveries/'.$f['first_to_complete_id'] : null,
                cta: 'Open the delivery',
            );
        }

        if (($handlesDocs || $encoder) && $toUpload > 0) {
            return self::action(
                'upload_delivery_docs',
                'Upload the delivery documents',
                $toUpload === 1
                    ? '1 delivery is waiting for its required files (DR, OR, IAR). Open it and upload them.'
                    : "{$toUpload} deliveries are waiting for their required files (DR, OR, IAR). Open them and upload the files.",
                tab: 'deliveries',
                href: $toUpload === 1 && self::filled($f, 'first_to_upload_id') ? '/deliveries/'.$f['first_to_upload_id'] : null,
                cta: 'Open the delivery',
            );
        }

        if (self::on($f, 'can_update_items') && $awaitingItems > 0) {
            return self::action(
                'update_items',
                'Update the delivered quantities',
                $awaitingItems === 1
                    ? 'A delivery has complete documents but no delivered quantity yet. Open it and enter what arrived, per PO line.'
                    : "{$awaitingItems} deliveries have complete documents but no delivered quantity yet. Open each one and enter what arrived, per PO line.",
                tab: 'deliveries',
                href: $awaitingItems === 1 && self::filled($f, 'first_awaiting_items_id') ? '/deliveries/'.$f['first_awaiting_items_id'] : null,
                cta: 'Open the delivery',
            );
        }

        if (($handlesDocs || $encoder) && $awaitingItems > 0) {
            return self::wait(
                'waiting_items',
                'With the PO Reviewer',
                'The delivery documents are complete. The PO Reviewer enters the delivered quantities next. Nothing to do until then.',
            );
        }

        if ($encoder && (int) ($f['active_deliveries'] ?? 0) === 0 && ($f['progress'] ?? null) !== 'full') {
            return self::action(
                'record_delivery',
                'Record the delivery',
                'Nothing has been delivered yet. When the goods arrive, record the delivery on the Deliveries tab with its invoice and IAR number.',
                tab: 'deliveries',
            );
        }

        // The PO is verified and the goods have not arrived (or the Encoder is still on the documents): say so, so the page is never silent.
        if ($staff && ! $encoder && ! $handlesDocs && ($toUpload + $toComplete) > 0) {
            return self::wait(
                'waiting_documents',
                'With the Encoder',
                'A delivery was recorded and its documents are still being uploaded and checked. You will be asked to enter the delivered quantities once they are marked complete.',
            );
        }

        if ($staff && ! $encoder && (int) ($f['active_deliveries'] ?? 0) === 0 && ($f['progress'] ?? null) !== 'full') {
            return self::wait(
                'waiting_delivery',
                'Waiting for the delivery',
                'This PO is verified. The Encoder records the delivery when the goods arrive. You will be asked to enter the delivered quantities after the documents are complete.',
            );
        }

        if (($encoder || $staff) && ($f['progress'] ?? null) === 'partial') {
            // A replacement never changes the delivered totals (R3), so the PO is still waiting for the rest of the order.
            // When replacements are in progress, say so, so the Encoder is not left wondering.
            $replacing = (int) ($f['replacement_open'] ?? 0);
            $note = $replacing > 0
                ? ($replacing === 1 ? ' 1 replacement is in progress (see the Replacements tab); it does not change what was delivered.' : " {$replacing} replacements are in progress (see the Replacements tab); they do not change what was delivered.")
                : '';

            return self::wait(
                'waiting_more',
                'Waiting for the rest of the order',
                'Part of the order has arrived. When more goods arrive, record the next delivery on the Deliveries tab.'.$note,
            );
        }

        return null;
    }

    /**
     * The steps of ONE DV. Used by the PO page (inside verified()) and, through forDvPage(), by the DV page.
     * Facts: dv_id, dv_status, dv_printed, dv_handovers (current trip), dv_return_reason, can_prepare_dv, can_handover,
     * can_receive_dv, can_disburse_dv.
     *
     * @param  array<string, mixed>  $f
     */
    public static function forDv(array $f): ?array
    {
        $href = '/dv-finance/vouchers/'.$f['dv_id'];
        $dvStatus = $f['dv_status'] ?? null;

        // Step 7.3b: the Finance steps of the DV, in the order of the work: Cashier, Finance receipt, Messenger handover. No new
        // permission: each is the permission of the button on the DV page (the Policy and DvRule still decide the action).
        if (self::on($f, 'can_disburse_dv') && $dvStatus === 'received_by_finance') {
            return self::action(
                'mark_disbursed',
                'Mark the payment as disbursed',
                'Finance has received this DV. Once the payment is made, open the DV and enter the payment details (check or ADA no., date, bank and account), or return the DV with remarks if something is wrong.',
                href: $href,
                cta: 'Open the DV',
            );
        }

        if (self::on($f, 'can_receive_dv') && $dvStatus === 'for_finance_processing') {
            return self::action(
                'confirm_receipt',
                'Confirm that Finance received the DV',
                'The DV package is with Finance. Open the DV and confirm receipt. After that you can mark the payment as disbursed or return the DV with remarks.',
                href: $href,
                cta: 'Open the DV',
            );
        }

        if (self::on($f, 'can_handover') && $dvStatus === 'for_finance_processing' && (int) ($f['dv_handovers'] ?? 0) === 0) {
            return self::action(
                'record_handover',
                'Record the handover to Finance',
                'This DV is for Finance processing. After you hand the package to Finance, open the DV and record the handover (date and time, who received it, and a scan of the signed copy if you have one).',
                href: $href,
                cta: 'Open the DV',
            );
        }

        // A returned DV cannot be edited until it is reopened as a draft (step 7.3a).
        if (self::on($f, 'can_prepare_dv') && $dvStatus === 'returned') {
            $reason = trim((string) ($f['dv_return_reason'] ?? ''));

            return self::action(
                'reopen_dv',
                'Reopen the returned DV',
                'Finance returned this DV'.($reason !== '' ? ': "'.$reason.'"' : ' with remarks').'. Open it and press "Reopen as draft", then correct what the remarks ask for.',
                href: $href,
                cta: 'Open the DV',
            );
        }

        if (self::on($f, 'can_prepare_dv') && $dvStatus === 'draft') {
            // Step 7.2b: a printed draft is ready to go; any edit clears the print, so this step only shows for an unedited, printed DV.
            if (self::on($f, 'dv_printed')) {
                return self::action(
                    'send_dv',
                    'Send the DV to Finance processing',
                    'The DV is printed. Check the printed copy and press "Send to Finance processing" on the DV page.',
                    href: $href,
                    cta: 'Open the DV',
                );
            }

            return self::action(
                'finish_dv',
                'Finish the DV',
                'The DV is still a draft. Open it, check the amounts and details, save, then print it.',
                href: $href,
                cta: 'Open the DV',
            );
        }

        return null;
    }

    /**
     * The same step on the DV page itself: no link (it would point at this page) and the wording points at the card below.
     *
     * @param  array<string, mixed>  $f
     */
    public static function forDvPage(array $f): ?array
    {
        $step = self::forDv($f);

        if ($step === null) {
            return null;
        }

        $reason = trim((string) ($f['dv_return_reason'] ?? ''));

        $step['message'] = match ($step['key']) {
            'mark_disbursed' => 'Finance has received this DV. Once the payment is made, enter the payment details in the Finance card, or return the DV there with remarks.',
            'confirm_receipt' => 'The DV package is with Finance. Press the receipt button in the Finance card.',
            'record_handover' => 'After you hand the package to Finance, record the handover in the Finance card.',
            'reopen_dv' => 'Finance returned this DV'.($reason !== '' ? ': "'.$reason.'"' : ' with remarks').'. Press "Reopen as draft" in the Finance card, then correct what the remarks ask for.',
            'send_dv' => 'The DV is printed. Check the printed copy, then press "Send to Finance processing" in the "Print and send" card.',
            'finish_dv' => 'The DV is still a draft. Check the amounts and details, save, then press "Print DV" in the "Print and send" card. The "Send to Finance processing" button appears only after the DV is printed.',
            default => $step['message'],
        };
        // Point at the card on this page (the page scrolls to it); no link to another page.
        $card = match ($step['key']) {
            'send_dv', 'finish_dv' => ['#print-send', 'Go to Print and send'],
            default => ['#finance-card', 'Go to the Finance card'],
        };
        [$step['href'], $step['cta']] = $card;

        return $step;
    }

    /**
     * The DV list: one step, furthest along first, from counts. Facts: can_disburse_dv/to_pay, can_receive_dv/to_receive,
     * can_handover/to_handover (for Finance processing, no handover since the last send), can_prepare_dv/to_reopen.
     *
     * @param  array<string, mixed>  $f
     */
    public static function forDvList(array $f): ?array
    {
        $jobs = [
            ['can_disburse_dv', 'to_pay', 'mark_disbursed', 'received_by_finance', 'for payment', 'Open each DV and enter the payment details (or return it with remarks).'],
            ['can_receive_dv', 'to_receive', 'confirm_receipt', 'for_finance_processing', 'for receipt', 'Open each DV and confirm that Finance received it.'],
            ['can_handover', 'to_handover', 'record_handover', 'for_finance_processing', 'for a handover', 'Open each DV that has no handover yet and record it after you hand the package to Finance.'],
            ['can_prepare_dv', 'to_reopen', 'reopen_dv', 'returned', 'to be reopened', 'Finance returned them. Open each DV, read the remarks and press "Reopen as draft".'],
        ];

        foreach ($jobs as [$permission, $count, $key, $status, $what, $message]) {
            $n = (int) ($f[$count] ?? 0);

            if (self::on($f, $permission) && $n > 0) {
                return self::action(
                    $key,
                    ($n === 1 ? '1 DV waits' : "{$n} DVs wait")." for you {$what}",
                    $message,
                    href: '/dv-finance/vouchers?status='.$status,
                    cta: 'Show them',
                );
            }
        }

        return null;
    }

    /**
     * The payment review queue (DV Processor). Facts: can_review_payment, open (open reviews without an active DV),
     * ready (POs ready for a review, property documents finished), blocked (ready except for property documents), tab.
     *
     * @param  array<string, mixed>  $f
     */
    public static function forReviewQueue(array $f): ?array
    {
        if (! self::on($f, 'can_review_payment')) {
            return null;
        }

        $open = (int) ($f['open'] ?? 0);
        $ready = (int) ($f['ready'] ?? 0);
        $blocked = (int) ($f['blocked'] ?? 0);
        $tab = $f['tab'] ?? null;
        $readyText = $ready === 1 ? '1 PO is ready for a payment review' : "{$ready} POs are ready for a payment review";

        if ($open > 0) {
            return self::action(
                'continue_review',
                $open === 1 ? '1 open review waits for you' : "{$open} open reviews wait for you",
                'Open each review, clear its checks and generate the DV.'.($ready > 0 ? " After that, {$readyText}." : ''),
                href: $tab === 'open' ? null : '/dv-finance?tab=open',
                cta: 'Show open reviews',
            );
        }

        if ($ready > 0) {
            return self::action(
                'start_review',
                $readyText,
                'Open the PO from the "Ready for DV review" list and start its payment review.'
                    .($blocked > 0 ? " POs still waiting for property documents are not counted ({$blocked})." : ''),
                href: $tab === 'ready' ? null : '/dv-finance?tab=ready',
                cta: 'Show ready POs',
            );
        }

        if ($blocked > 0) {
            return self::wait(
                'waiting_property',
                'Waiting for the property documents',
                ($blocked === 1 ? '1 PO has' : "{$blocked} POs have").' delivered lines that the Inventory Team still has to finish. The payment review comes after that.',
            );
        }

        return null;
    }

    /**
     * The page of ONE property line. Facts: source_problem, has_decision, band (par|ics|below|not_equipment),
     * missing (par|sub_par|ics), issued (same values), can_decide, can_par, can_ics, remarks_if_equipment, next_item_id.
     *
     * @param  array<string, mixed>  $f
     */
    public static function forPropertyLine(array $f): ?array
    {
        if (self::on($f, 'source_problem')) {
            return null;
        }

        $decide = self::on($f, 'can_decide');
        $par = self::on($f, 'can_par');
        $ics = self::on($f, 'can_ics');

        if (! self::on($f, 'has_decision')) {
            if ($decide) {
                return self::action(
                    'decide_equipment',
                    'Decide whether this is equipment',
                    'Record the equipment decision in section 1 below.'
                        .(self::on($f, 'remarks_if_equipment') ? ' Its unit price is below the ICS minimum: if it is equipment, remarks are required.' : ''),
                    href: '#decision',
                    cta: 'Go to the decision',
                );
            }

            return $par || $ics
                ? self::wait('waiting_decision', 'Waiting for the equipment decision', 'The documents can be issued after the equipment decision is recorded.')
                : null;
        }

        $missing = array_values((array) ($f['missing'] ?? []));

        if ($missing !== []) {
            if ($par && in_array('par', $missing, true)) {
                return self::action('issue_par', 'Issue the PAR and the Sub-PAR', 'Fill in the form in section 2 below. The PAR and its Sub-PAR are issued together.', href: '#documents', cta: 'Go to the form');
            }

            if ($par && in_array('sub_par', $missing, true)) {
                return self::action('issue_sub_par', 'Issue the Sub-PAR', 'The PAR is issued. Issue the Sub-PAR in section 2 below.', href: '#documents', cta: 'Go to the form');
            }

            if ($ics && in_array('ics', $missing, true)) {
                return self::action('issue_ics', 'Issue the ICS', 'Fill in the ICS form in section 2 below.', href: '#documents', cta: 'Go to the form');
            }

            return $decide || $par || $ics
                ? self::wait('waiting_documents', 'Waiting for the property documents', 'The decision is recorded. Someone who may issue this document has to do it next.')
                : null;
        }

        $issued = array_values((array) ($f['issued'] ?? []));
        $next = self::filled($f, 'next_item_id') ? '/property-documents/items/'.$f['next_item_id'] : null;
        $canPrint = ($par && array_intersect($issued, ['par', 'sub_par']) !== []) || ($ics && in_array('ics', $issued, true));

        if ($canPrint) {
            return self::action(
                'print_forms',
                'Print the forms',
                'Every document of this line is issued. Print each form in section 2 below for signature.'.($next ? ' When they are printed, open the next pending line of this PO.' : ''),
                href: $next ?? '#documents',
                cta: $next ? 'Open the next pending line' : 'Go to the forms',
            );
        }

        if ($next && ($decide || $par || $ics)) {
            return self::action(
                'next_line',
                'Done: open the next pending line',
                ($f['band'] ?? null) === 'below'
                    ? 'The decision and its remarks are recorded. This price needs no PAR or ICS.'
                    : 'Nothing is left to do on this line.',
                href: $next,
                cta: 'Open the next pending line',
            );
        }

        return null;
    }

    /**
     * The property list. Facts: waiting (pending lines this person can act on), tab.
     *
     * @param  array<string, mixed>  $f
     */
    public static function forPropertyList(array $f): ?array
    {
        $n = (int) ($f['waiting'] ?? 0);

        if ($n <= 0) {
            return null;
        }

        return self::action(
            'property_lines',
            $n === 1 ? '1 line is waiting for you' : "{$n} lines are waiting for you",
            'Open a line in the Pending tab to record its equipment decision or issue its document.',
            href: ($f['tab'] ?? null) === 'pending' ? null : '/property-documents?tab=pending',
            cta: 'Show pending lines',
        );
    }

    /**
     * The next step on the page of ONE delivery.
     *
     * @param  array<string, mixed>  $f
     * @return array{key: string, title: string, message: string, tone: string, tab: string|null, href: string|null, cta: string|null}|null
     */
    public static function forDelivery(array $f): ?array
    {
        $status = (string) ($f['status'] ?? '');
        $missing = array_values((array) ($f['missing'] ?? []));

        if ($status === 'for_uploading') {
            if (self::on($f, 'can_upload') && $missing !== []) {
                return self::action(
                    'upload_documents',
                    'Upload the required documents',
                    'Still missing: '.implode(', ', $missing).'. Upload them in the Documents section below. When every required file is there, you can mark the delivery complete.',
                    href: '#documents',
                    cta: 'Go to the Documents',
                );
            }

            if (self::on($f, 'can_complete') && $missing === []) {
                return self::action(
                    'mark_complete',
                    'Review the documents and mark them complete',
                    'Every required file is uploaded. Check them in the Documents section below, then press Mark complete. Until you do, the PO Reviewer cannot enter the delivered quantities.',
                    href: '#documents',
                    cta: 'Go to Mark complete',
                );
            }

            if (self::on($f, 'can_update_items') && ! self::on($f, 'handles_documents')) {
                return self::wait('waiting_documents', 'With the Encoder', 'The delivery documents are still being uploaded. You can enter the delivered quantities once they are marked complete.');
            }

            return null;
        }

        if ($status === 'complete' && ! self::on($f, 'has_items')) {
            if (self::on($f, 'can_update_items')) {
                return self::action(
                    'update_items',
                    'Update the delivered quantities',
                    'The documents are complete. Enter what arrived, per PO line, in the Delivered items section below.',
                    href: '#delivered-items',
                    cta: 'Go to Delivered items',
                );
            }

            if (self::on($f, 'handles_documents')) {
                return self::wait('waiting_items', 'With the PO Reviewer', 'The documents are complete. The PO Reviewer enters the delivered quantities next. Nothing to do until then.');
            }
        }

        // Quantities are in: the property documents come next (only while a line of this delivery is still pending).
        $pending = (int) ($f['property_pending'] ?? 0);

        if ($status === 'complete' && self::on($f, 'has_items') && $pending > 0) {
            if (self::on($f, 'can_property')) {
                return self::action(
                    'property',
                    'Property documents are waiting',
                    ($pending === 1 ? '1 line of this delivery still needs' : "{$pending} lines of this delivery still need").' the equipment decision or the PAR, Sub-PAR or ICS.',
                    href: '/property-documents?tab=pending&search='.rawurlencode((string) ($f['iar_number'] ?? '')),
                    cta: 'Open Property documents',
                );
            }

            if (self::on($f, 'can_update_items') || self::on($f, 'handles_documents')) {
                return self::wait('property_next', 'Quantities updated', 'The delivered quantities are recorded. The Inventory Team does the property documents next.');
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $f */
    private static function on(array $f, string $key): bool
    {
        return (bool) ($f[$key] ?? false);
    }

    /** @param  array<string, mixed>  $f */
    private static function filled(array $f, string $key): bool
    {
        return isset($f[$key]) && $f[$key] !== '';
    }

    /** @return array{key: string, title: string, message: string, tone: string, tab: string|null, href: string|null, cta: string|null} */
    private static function action(string $key, string $title, string $message, ?string $tab = null, ?string $href = null, ?string $cta = null): array
    {
        return ['key' => $key, 'title' => $title, 'message' => $message, 'tone' => 'action', 'tab' => $tab, 'href' => $href, 'cta' => $cta];
    }

    /** @return array{key: string, title: string, message: string, tone: string, tab: string|null, href: string|null, cta: string|null} */
    private static function wait(string $key, string $title, string $message): array
    {
        return ['key' => $key, 'title' => $title, 'message' => $message, 'tone' => 'wait', 'tab' => null, 'href' => null, 'cta' => null];
    }

    /** @param  array<string, mixed>  $f */
    private static function checklistHint(array $f): string
    {
        // Step 4.8e: papers with no pages and no file matter more than missing ticks.
        $unknown = (int) ($f['not_identified'] ?? 0);

        if ($unknown > 0) {
            return $unknown === 1
                ? ' 1 required paper is not identified yet (marked red on the checklist).'
                : " {$unknown} required papers are not identified yet (marked red on the checklist).";
        }

        $left = (int) ($f['checklist_left'] ?? 0);

        return $left > 0 ? " Also mark the supplier papers checklist ({$left} required not marked)." : '';
    }

    /** @param  array<string, mixed>  $f */
    private static function reviewHint(array $f): string
    {
        if ((int) ($f['checklist_updated'] ?? 0) > 0) {
            return ' The checklist changed since you last marked it: check the Documents tab.';
        }

        return (int) ($f['checklist_left'] ?? 0) > 0 ? ' The supplier papers checklist is not completed.' : '';
    }
}
