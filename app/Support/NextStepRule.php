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
 *   progress (not_delivered|partial|full|null), can_encode, can_upload_delivery_docs, can_update_items,
 *   active_deliveries (not voided), deliveries_to_upload / first_to_upload_id (For uploading, a required file missing),
 *   deliveries_to_complete / first_to_complete_id (For uploading, every required file there: only "Mark complete" is left),
 *   deliveries_awaiting_items / first_awaiting_items_id (Documents complete, no delivered quantity entered yet),
 *   property_pending, can_property,
 *   can_review_payment, payment_can_start, eligible_deliveries, review_id, review_ready, can_prepare_dv, dv_id, dv_status, dv_printed,
 *   (step 7.3b, the Finance steps of the DV) can_handover (dv.forward), can_receive_dv (finance.receive), can_disburse_dv (finance.mark-disbursed),
 *   dv_handovers (how many handovers are recorded), dv_return_reason (Finance's remark on a returned DV)
 *
 * THE ORDER OF THE WORK (the flow strip of the PO page): delivery -> delivery documents complete -> delivered quantities updated
 * (PO Reviewer) -> property documents (Inventory Team) -> payment review -> DV (draft, send) -> handover (Messenger) -> receipt and payment (Finance). So "Start a payment review" is only suggested when no
 * property line is pending; until then the payment person is told to wait.
 *
 * NOTE payment_can_start only says the person MAY press "Payment review" (the PO is verified); it does not say a delivery is ready.
 * eligible_deliveries (documents complete, quantities entered, not on an open review) must be above zero.
 *
 * Facts for ONE delivery (forDelivery): status (for_uploading|complete|voided), can_upload, can_complete, missing (list of file names),
 *   can_update_items, has_items (an active delivered-quantity row exists), handles_documents (delivery.upload-docs or delivery.encode).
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
                'Add the signed PO and its attachments on the Documents tab. Then submit the PO to the PO Reviewer.',
                tab: 'documents',
            );
        }

        if (self::on($f, 'can_submit')) {
            return self::action(
                'submit',
                'Submit the PO to the Reviewer',
                'The PO Bundle is uploaded. Check the combined PDF on the Documents tab, then press Submit to Reviewer at the top of the page.',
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
                'Check the PO details against the combined PDF on the Documents tab. Press Verify if they match, or Escalate with remarks if something is wrong.',
                tab: 'documents',
            );
        }

        if (self::on($f, 'is_uploader')) {
            return self::wait('waiting_reviewer', 'With the PO Reviewer', 'This PO was submitted. Nothing to do until the PO Reviewer verifies it or escalates it.');
        }

        return null;
    }

    /** @param  array<string, mixed>  $f */
    private static function escalated(array $f): ?array
    {
        if (self::on($f, 'can_send_back') || self::on($f, 'can_edit')) {
            return self::action(
                'fix_escalation',
                'Fix the escalated PO',
                'The PO Reviewer found a problem (see the remarks below). Correct the details with Edit, then press Send back to Reviewer.',
                href: isset($f['po_id']) ? '/purchase-orders/'.$f['po_id'].'/edit' : null,
                cta: 'Edit the PO',
            );
        }

        if (self::on($f, 'is_uploader') || self::on($f, 'can_verify')) {
            return self::wait('waiting_admin', 'With the Admin', 'This PO was escalated. The Admin is fixing the details and will send it back to the PO Reviewer.');
        }

        return null;
    }

    /** @param  array<string, mixed>  $f */
    private static function verified(array $f): ?array
    {
        // Furthest along first: the DV (from Finance's payment back to the draft), then the payment review.
        if (self::filled($f, 'dv_id')) {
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
        }

        if (self::on($f, 'can_review_payment') && self::filled($f, 'review_id')) {
            $ready = self::on($f, 'review_ready');

            return self::action(
                $ready ? 'generate_dv' : 'continue_review',
                $ready ? 'Generate the DV' : 'Continue the payment review',
                $ready
                    ? 'The payment review passes its checks. Open it and press Generate DV.'
                    : 'A payment review is open. Mark the supplier checklist and clear the failing checks.',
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
                    .' ready for a payment review. Press Payment review at the top of the page to start one.',
            );
        }

        if ($paymentPerson) {
            return self::wait(
                'waiting_property',
                'Waiting for the property documents',
                'The Inventory Team still has to finish the equipment decisions and the PAR, Sub-PAR or ICS. The payment review comes after that.',
            );
        }

        return self::deliverySteps($f);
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
                    ? 'A delivery has complete documents but no delivered quantity yet. Open it and enter what arrived, per PO line and date.'
                    : "{$awaitingItems} deliveries have complete documents but no delivered quantity yet. Open each one and enter what arrived, per PO line and date.",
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
            return self::wait(
                'waiting_more',
                'Waiting for the rest of the order',
                'Part of the order has arrived. When more goods arrive, record the next delivery on the Deliveries tab.',
            );
        }

        return null;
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
                );
            }

            if (self::on($f, 'can_complete') && $missing === []) {
                return self::action(
                    'mark_complete',
                    'Review the documents and mark them complete',
                    'Every required file is uploaded. Check them in the Documents section below, then press Mark complete. Until you do, the PO Reviewer cannot enter the delivered quantities.',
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
                    'The documents are complete. Enter what arrived, per PO line and date, in the Delivered items section below.',
                );
            }

            if (self::on($f, 'handles_documents')) {
                return self::wait('waiting_items', 'With the PO Reviewer', 'The documents are complete. The PO Reviewer enters the delivered quantities next. Nothing to do until then.');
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
}
