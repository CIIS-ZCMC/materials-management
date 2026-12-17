<?php

namespace Tests\Unit;

use App\Support\NextStepRule;
use PHPUnit\Framework\TestCase;

/*
| "Your next step" (NextStepRule). Pure function: no database, no Laravel. Run:
|   php artisan test --filter=NextStepRuleTest
*/
class NextStepRuleTest extends TestCase
{
    public function test_a_draft_without_documents_asks_the_uploader_to_upload_the_bundle(): void
    {
        $step = NextStepRule::resolve('draft', ['can_upload' => true, 'has_documents' => false]);

        $this->assertSame('upload_bundle', $step['key']);
        $this->assertSame('action', $step['tone']);
        $this->assertSame('documents', $step['tab']);
    }

    public function test_a_draft_with_documents_asks_the_uploader_to_submit(): void
    {
        $step = NextStepRule::resolve('draft', ['can_upload' => true, 'has_documents' => true, 'can_submit' => true]);

        $this->assertSame('submit', $step['key']);
        $this->assertSame('documents', $step['tab']);
    }

    public function test_a_draft_means_nothing_to_someone_who_cannot_upload(): void
    {
        $this->assertNull(NextStepRule::resolve('draft', ['can_upload' => false, 'has_documents' => false]));
        $this->assertNull(NextStepRule::resolve('draft', []));
    }

    public function test_an_uploaded_po_asks_the_reviewer_to_review_and_tells_the_uploader_to_wait(): void
    {
        $reviewer = NextStepRule::resolve('uploaded', ['can_verify' => true, 'can_escalate' => true]);
        $uploader = NextStepRule::resolve('uploaded', ['is_uploader' => true]);

        $this->assertSame('review', $reviewer['key']);
        $this->assertSame('action', $reviewer['tone']);
        $this->assertSame('waiting_reviewer', $uploader['key']);
        $this->assertSame('wait', $uploader['tone']);
        $this->assertNull($uploader['tab']);
        $this->assertNull(NextStepRule::resolve('uploaded', []));
    }

    public function test_a_person_who_can_review_and_upload_gets_the_review_step(): void
    {
        $step = NextStepRule::resolve('uploaded', ['can_verify' => true, 'is_uploader' => true]);

        $this->assertSame('review', $step['key']);
    }

    public function test_an_escalated_po_asks_the_admin_to_fix_it_with_a_link_to_the_edit_page(): void
    {
        $admin = NextStepRule::resolve('escalated', ['can_send_back' => true, 'can_edit' => true, 'po_id' => 12]);
        $waiting = NextStepRule::resolve('escalated', ['can_verify' => true]);

        $this->assertSame('fix_escalation', $admin['key']);
        $this->assertSame('/purchase-orders/12/edit', $admin['href']);
        $this->assertSame('waiting_procurement', $waiting['key']);
        $this->assertSame('wait', $waiting['tone']);
    }

    public function test_the_encoder_is_asked_to_record_the_first_delivery_only_while_none_exists(): void
    {
        $first = NextStepRule::resolve('verified', ['can_encode' => true, 'progress' => 'not_delivered', 'active_deliveries' => 0]);

        $this->assertSame('record_delivery', $first['key']);
        $this->assertSame('deliveries', $first['tab']);

        // A delivery exists (for example one whose documents are complete): no "record the delivery" nagging.
        $this->assertNull(NextStepRule::resolve('verified', ['can_encode' => true, 'progress' => 'not_delivered', 'active_deliveries' => 1]));
    }

    public function test_the_encoder_gets_upload_then_mark_complete_then_waits_for_the_reviewer(): void
    {
        $upload = NextStepRule::resolve('verified', ['can_encode' => true, 'can_upload_delivery_docs' => true, 'active_deliveries' => 1, 'deliveries_to_upload' => 1, 'first_to_upload_id' => 7]);
        $complete = NextStepRule::resolve('verified', ['can_encode' => true, 'can_upload_delivery_docs' => true, 'active_deliveries' => 1, 'deliveries_to_complete' => 1, 'first_to_complete_id' => 7]);
        $wait = NextStepRule::resolve('verified', ['can_encode' => true, 'can_upload_delivery_docs' => true, 'active_deliveries' => 1, 'deliveries_awaiting_items' => 1, 'progress' => 'not_delivered']);

        $this->assertSame('upload_delivery_docs', $upload['key']);
        $this->assertSame('/deliveries/7', $upload['href']);
        $this->assertSame('mark_complete', $complete['key']);
        $this->assertSame('/deliveries/7', $complete['href']);
        $this->assertSame('deliveries', $complete['tab']);
        $this->assertSame('waiting_items', $wait['key']);
        $this->assertSame('wait', $wait['tone']);
    }

    public function test_several_deliveries_open_the_deliveries_tab_instead_of_one_delivery(): void
    {
        $step = NextStepRule::resolve('verified', ['can_upload_delivery_docs' => true, 'deliveries_to_complete' => 2, 'first_to_complete_id' => 7]);

        $this->assertNull($step['href']);
        $this->assertSame('deliveries', $step['tab']);
        $this->assertStringContainsString('2 deliveries', $step['message']);
    }

    public function test_the_reviewer_is_asked_to_update_the_delivered_quantities_once_the_documents_are_complete(): void
    {
        $step = NextStepRule::resolve('verified', ['can_update_items' => true, 'deliveries_awaiting_items' => 1, 'first_awaiting_items_id' => 4]);

        $this->assertSame('update_items', $step['key']);
        $this->assertSame('action', $step['tone']);
        $this->assertSame('/deliveries/4', $step['href']);

        // Nothing to update while the documents are still being uploaded: the reviewer is told the delivery is with the Encoder.
        $waiting = NextStepRule::resolve('verified', ['can_update_items' => true, 'deliveries_to_upload' => 1]);

        $this->assertSame('waiting_documents', $waiting['key']);
        $this->assertSame('wait', $waiting['tone']);
    }

    public function test_a_partly_delivered_po_only_tells_the_encoder_to_wait_for_the_rest(): void
    {
        $step = NextStepRule::resolve('verified', ['can_encode' => true, 'progress' => 'partial', 'active_deliveries' => 1]);

        $this->assertSame('waiting_more', $step['key']);
        $this->assertSame('wait', $step['tone']);
        $this->assertNull(NextStepRule::resolve('verified', ['can_encode' => true, 'progress' => 'full', 'active_deliveries' => 1]));
    }

    public function test_the_delivery_page_asks_for_files_then_for_mark_complete(): void
    {
        $upload = NextStepRule::forDelivery(['status' => 'for_uploading', 'can_upload' => true, 'can_complete' => true, 'missing' => ['IAR', 'DR']]);
        $complete = NextStepRule::forDelivery(['status' => 'for_uploading', 'can_upload' => true, 'can_complete' => true, 'missing' => []]);

        $this->assertSame('upload_documents', $upload['key']);
        $this->assertStringContainsString('IAR, DR', $upload['message']);
        $this->assertSame('mark_complete', $complete['key']);
        $this->assertSame('action', $complete['tone']);
    }

    public function test_the_delivery_page_buttons_scroll_to_the_section_of_the_step(): void
    {
        $this->assertSame('#documents', NextStepRule::forDelivery(['status' => 'for_uploading', 'can_upload' => true, 'missing' => ['IAR']])['href']);
        $complete = NextStepRule::forDelivery(['status' => 'for_uploading', 'can_complete' => true, 'missing' => []]);
        $this->assertSame('#documents', $complete['href']);
        $this->assertSame('Go to Mark complete', $complete['cta']);
        $this->assertSame('#delivered-items', NextStepRule::forDelivery(['status' => 'complete', 'can_update_items' => true, 'has_items' => false])['href']);
    }

    public function test_the_delivery_page_hands_over_to_the_reviewer_after_mark_complete(): void
    {
        $reviewer = NextStepRule::forDelivery(['status' => 'complete', 'can_update_items' => true, 'has_items' => false]);
        $encoder = NextStepRule::forDelivery(['status' => 'complete', 'handles_documents' => true, 'has_items' => false]);
        $waiting = NextStepRule::forDelivery(['status' => 'for_uploading', 'can_update_items' => true, 'missing' => ['IAR']]);

        $this->assertSame('update_items', $reviewer['key']);
        $this->assertSame('waiting_items', $encoder['key']);
        $this->assertSame('wait', $encoder['tone']);
        $this->assertSame('waiting_documents', $waiting['key']);

        // Items already entered, a voided delivery, nobody involved: nothing to say.
        $this->assertNull(NextStepRule::forDelivery(['status' => 'complete', 'can_update_items' => true, 'has_items' => true]));
        $this->assertNull(NextStepRule::forDelivery(['status' => 'voided', 'can_upload' => true]));
        $this->assertNull(NextStepRule::forDelivery([]));
    }

    public function test_the_reviewer_and_procurement_wait_for_the_delivery_after_the_po_is_verified(): void
    {
        $reviewer = NextStepRule::resolve('verified', ['is_reviewer' => true, 'active_deliveries' => 0, 'progress' => 'not_delivered']);
        $procurement = NextStepRule::resolve('verified', ['is_uploader' => true, 'active_deliveries' => 0]);
        $documents = NextStepRule::resolve('verified', ['is_reviewer' => true, 'active_deliveries' => 1, 'deliveries_to_upload' => 1]);

        $this->assertSame('waiting_delivery', $reviewer['key']);
        $this->assertSame('wait', $reviewer['tone']);
        $this->assertNull($reviewer['tab']);
        $this->assertSame('waiting_delivery', $procurement['key']);
        $this->assertSame('waiting_documents', $documents['key']);
        $this->assertSame('wait', $documents['tone']);
    }

    public function test_nobody_waits_when_the_po_is_fully_delivered_or_the_person_has_no_part_in_it(): void
    {
        $this->assertNull(NextStepRule::resolve('verified', ['is_reviewer' => true, 'active_deliveries' => 1, 'progress' => 'full']));
        $this->assertNull(NextStepRule::resolve('verified', ['active_deliveries' => 0]));
    }

    public function test_the_payment_review_waits_for_the_property_documents(): void
    {
        $facts = ['can_review_payment' => true, 'payment_can_start' => true, 'eligible_deliveries' => 1];

        $pending = NextStepRule::resolve('verified', [...$facts, 'property_pending' => 2]);
        $done = NextStepRule::resolve('verified', [...$facts, 'property_pending' => 0]);

        $this->assertSame('waiting_property', $pending['key']);
        $this->assertSame('wait', $pending['tone']);
        $this->assertSame('start_review', $done['key']);
        $this->assertSame('action', $done['tone']);
    }

    public function test_property_pending_points_to_the_property_list_for_this_po(): void
    {
        $step = NextStepRule::resolve('verified', ['can_property' => true, 'property_pending' => 3, 'po_number' => 'PO 26/001']);

        $this->assertSame('property', $step['key']);
        $this->assertSame('/property-documents?tab=pending&search=PO%2026%2F001', $step['href']);
        $this->assertStringContainsString('3 delivered lines', $step['message']);
        $this->assertNull(NextStepRule::resolve('verified', ['can_property' => true, 'property_pending' => 0]));
    }

    public function test_the_payment_steps_go_from_the_dv_back_to_the_review_and_the_start(): void
    {
        $dv = NextStepRule::resolve('verified', ['can_prepare_dv' => true, 'dv_id' => 5, 'dv_status' => 'draft', 'can_review_payment' => true, 'review_id' => 9]);
        $returned = NextStepRule::resolve('verified', ['can_prepare_dv' => true, 'dv_id' => 5, 'dv_status' => 'returned']);
        $ready = NextStepRule::resolve('verified', ['can_review_payment' => true, 'review_id' => 9, 'review_ready' => true]);
        $open = NextStepRule::resolve('verified', ['can_review_payment' => true, 'review_id' => 9, 'review_ready' => false]);
        $start = NextStepRule::resolve('verified', ['can_review_payment' => true, 'payment_can_start' => true, 'eligible_deliveries' => 2]);

        $this->assertSame('finish_dv', $dv['key']);
        $this->assertSame('/dv-finance/vouchers/5', $dv['href']);
        // Step 7.3b: a returned DV cannot be edited until it is reopened, so the step is "reopen", not "fix".
        $this->assertSame('reopen_dv', $returned['key']);
        $this->assertSame('Reopen the returned DV', $returned['title']);
        $this->assertSame('generate_dv', $ready['key']);
        $this->assertSame('/payment-reviews/9', $ready['href']);
        $this->assertSame('continue_review', $open['key']);
        $this->assertSame('start_review', $start['key']);
        $this->assertStringContainsString('2 deliveries', $start['message']);
        $this->assertNull($start['tab']);
        $this->assertNull($start['href']);
        $linked = NextStepRule::resolve('verified', ['po_id' => 4, 'can_review_payment' => true, 'payment_can_start' => true, 'eligible_deliveries' => 1]);
        $this->assertSame('/payment-reviews/create?purchase_order=4', $linked['href']);
    }

    public function test_a_printed_draft_dv_is_ready_to_send_but_an_unprinted_one_is_not(): void
    {
        $printed = NextStepRule::resolve('verified', ['can_prepare_dv' => true, 'dv_id' => 5, 'dv_status' => 'draft', 'dv_printed' => true]);
        $unprinted = NextStepRule::resolve('verified', ['can_prepare_dv' => true, 'dv_id' => 5, 'dv_status' => 'draft', 'dv_printed' => false]);
        $returned = NextStepRule::resolve('verified', ['can_prepare_dv' => true, 'dv_id' => 5, 'dv_status' => 'returned', 'dv_printed' => true]);

        $this->assertSame('send_dv', $printed['key']);
        $this->assertSame('/dv-finance/vouchers/5', $printed['href']);
        $this->assertSame('finish_dv', $unprinted['key']);
        $this->assertSame('reopen_dv', $returned['key']); // step 7.3b: a returned DV is reopened first, whatever its print flag says
        $this->assertNull(NextStepRule::resolve('verified', ['can_prepare_dv' => false, 'dv_id' => 5, 'dv_status' => 'draft', 'dv_printed' => true]));
    }

    public function test_no_payment_review_is_suggested_while_no_delivery_is_ready(): void
    {
        // The Payment review button exists on every verified PO, so can_start alone must not trigger the banner.
        $this->assertNull(NextStepRule::resolve('verified', ['can_review_payment' => true, 'payment_can_start' => true]));
        $this->assertNull(NextStepRule::resolve('verified', ['can_review_payment' => true, 'payment_can_start' => true, 'eligible_deliveries' => 0]));
    }

    public function test_a_dv_that_is_past_draft_is_not_a_next_step(): void
    {
        $this->assertNull(NextStepRule::resolve('verified', ['can_prepare_dv' => true, 'dv_id' => 5, 'dv_status' => 'for_finance']));
    }

    public function test_a_review_with_a_dv_never_asks_to_generate_the_dv_again(): void
    {
        $base = ['can_review_payment' => true, 'can_prepare_dv' => true, 'review_id' => 3, 'review_ready' => true, 'dv_id' => 5];

        $this->assertSame('with_finance', NextStepRule::resolve('verified', $base + ['dv_status' => 'for_finance_processing', 'dv_handovers' => 1])['key']);
        $this->assertSame('with_cashier', NextStepRule::resolve('verified', $base + ['dv_status' => 'received_by_finance'])['key']);
        $this->assertSame('wait', NextStepRule::resolve('verified', $base + ['dv_status' => 'for_finance_processing'])['tone']);
        $this->assertSame('finish_dv', NextStepRule::resolve('verified', $base + ['dv_status' => 'draft'])['key']);
        $this->assertSame('generate_dv', NextStepRule::resolve('verified', ['can_review_payment' => true, 'review_id' => 3, 'review_ready' => true])['key']);
    }

    // ---- step 7.3b: the Finance steps of the DV ----------------------------------------------------------------

    public function test_the_messenger_is_asked_to_record_the_handover_until_one_exists(): void
    {
        $facts = ['can_handover' => true, 'dv_id' => 5, 'dv_status' => 'for_finance_processing', 'dv_handovers' => 0];
        $step = NextStepRule::resolve('verified', $facts);

        $this->assertSame('record_handover', $step['key']);
        $this->assertSame('action', $step['tone']);
        $this->assertSame('/dv-finance/vouchers/5', $step['href']);
        $this->assertNull($step['tab']);

        // recorded: nothing left for the Messenger; wrong status or no permission: nothing either
        $this->assertNull(NextStepRule::resolve('verified', [...$facts, 'dv_handovers' => 1]));
        $this->assertNull(NextStepRule::resolve('verified', [...$facts, 'dv_status' => 'draft']));
        $this->assertNull(NextStepRule::resolve('verified', [...$facts, 'can_handover' => false]));
    }

    public function test_finance_is_asked_to_confirm_receipt_of_a_dv_that_is_for_finance_processing(): void
    {
        $facts = ['can_receive_dv' => true, 'dv_id' => 5, 'dv_status' => 'for_finance_processing'];
        $step = NextStepRule::resolve('verified', $facts);

        $this->assertSame('confirm_receipt', $step['key']);
        $this->assertSame('/dv-finance/vouchers/5', $step['href']);

        // receipt does not wait for the handover record
        $this->assertSame('confirm_receipt', NextStepRule::resolve('verified', [...$facts, 'dv_handovers' => 2])['key']);
        $this->assertNull(NextStepRule::resolve('verified', [...$facts, 'dv_status' => 'received_by_finance']));
        $this->assertNull(NextStepRule::resolve('verified', [...$facts, 'can_receive_dv' => false]));
    }

    public function test_the_cashier_is_asked_to_mark_the_payment_of_a_dv_finance_received(): void
    {
        $facts = ['can_disburse_dv' => true, 'dv_id' => 5, 'dv_status' => 'received_by_finance'];
        $step = NextStepRule::resolve('verified', $facts);

        $this->assertSame('mark_disbursed', $step['key']);
        $this->assertSame('/dv-finance/vouchers/5', $step['href']);
        $this->assertNull(NextStepRule::resolve('verified', [...$facts, 'dv_status' => 'payment_disbursed']));
        $this->assertNull(NextStepRule::resolve('verified', [...$facts, 'dv_status' => 'for_finance_processing']));
        $this->assertNull(NextStepRule::resolve('verified', [...$facts, 'can_disburse_dv' => false]));
    }

    public function test_the_dv_processor_is_asked_to_reopen_a_returned_dv_and_sees_the_finance_remark(): void
    {
        $facts = ['can_prepare_dv' => true, 'dv_id' => 5, 'dv_status' => 'returned', 'dv_return_reason' => 'Wrong bank details'];
        $step = NextStepRule::resolve('verified', $facts);

        $this->assertSame('reopen_dv', $step['key']);
        $this->assertSame('/dv-finance/vouchers/5', $step['href']);
        $this->assertStringContainsString('Wrong bank details', $step['message']);
        $this->assertStringContainsString('Reopen as draft', $step['message']);

        // without a remark the message still reads well; after the reopen the old "finish" step is back
        $this->assertStringContainsString('with remarks', NextStepRule::resolve('verified', ['can_prepare_dv' => true, 'dv_id' => 5, 'dv_status' => 'returned'])['message']);
        $this->assertSame('finish_dv', NextStepRule::resolve('verified', [...$facts, 'dv_status' => 'draft'])['key']);
        $this->assertNull(NextStepRule::resolve('verified', [...$facts, 'can_prepare_dv' => false]));
    }

    public function test_the_furthest_finance_step_wins_when_one_person_holds_several_jobs(): void
    {
        $all = ['can_handover' => true, 'can_receive_dv' => true, 'can_disburse_dv' => true, 'can_prepare_dv' => true, 'dv_id' => 5];

        $this->assertSame('confirm_receipt', NextStepRule::resolve('verified', [...$all, 'dv_status' => 'for_finance_processing'])['key']);
        $this->assertSame('mark_disbursed', NextStepRule::resolve('verified', [...$all, 'dv_status' => 'received_by_finance'])['key']);
        $this->assertSame('reopen_dv', NextStepRule::resolve('verified', [...$all, 'dv_status' => 'returned'])['key']);
    }

    public function test_other_statuses_have_no_next_step(): void
    {
        foreach (['for_termination_approval', 'for_termination', 'cancelled', 'terminated', 'unknown'] as $status) {
            $this->assertNull(NextStepRule::resolve($status, ['can_encode' => true, 'can_verify' => true, 'can_upload' => true]));
        }
    }

    public function test_delivery_with_quantities_says_property_documents_are_next(): void
    {
        $this->assertSame('property_next', NextStepRule::forDelivery(['status' => 'complete', 'has_items' => true, 'property_pending' => 2, 'can_update_items' => true])['key']);
    }

    public function test_delivery_page_links_the_inventory_team_to_property_documents(): void
    {
        $this->assertSame('property', NextStepRule::forDelivery(['status' => 'complete', 'has_items' => true, 'property_pending' => 2, 'can_property' => true])['key']);
        $this->assertNull(NextStepRule::forDelivery(['status' => 'complete', 'has_items' => true, 'property_pending' => 2]));
    }

    public function test_line_without_a_decision_asks_for_it_or_says_wait(): void
    {
        $this->assertSame('decide_equipment', NextStepRule::forPropertyLine(['can_decide' => true])['key']);
        $this->assertSame('waiting_decision', NextStepRule::forPropertyLine(['can_par' => true])['key']);
        $this->assertNull(NextStepRule::forPropertyLine(['can_decide' => true, 'source_problem' => true]));
    }

    public function test_low_price_line_mentions_the_remarks(): void
    {
        $this->assertStringContainsString('remarks are required', NextStepRule::forPropertyLine(['can_decide' => true, 'remarks_if_equipment' => true])['message']);
    }

    public function test_line_asks_for_par_then_sub_par_or_ics(): void
    {
        $this->assertSame('issue_par', NextStepRule::forPropertyLine(['has_decision' => true, 'missing' => ['par', 'sub_par'], 'can_par' => true])['key']);
        $this->assertSame('issue_sub_par', NextStepRule::forPropertyLine(['has_decision' => true, 'missing' => ['sub_par'], 'can_par' => true])['key']);
        $this->assertSame('issue_ics', NextStepRule::forPropertyLine(['has_decision' => true, 'missing' => ['ics'], 'can_ics' => true])['key']);
        $this->assertSame('waiting_documents', NextStepRule::forPropertyLine(['has_decision' => true, 'missing' => ['ics'], 'can_par' => true])['key']);
    }

    public function test_finished_line_asks_to_print_then_links_the_next_line(): void
    {
        $step = NextStepRule::forPropertyLine(['has_decision' => true, 'issued' => ['ics'], 'can_ics' => true, 'next_item_id' => 7]);
        $this->assertSame('print_forms', $step['key']);
        $this->assertSame('/property-documents/items/7', $step['href']);
        $this->assertSame('#documents', NextStepRule::forPropertyLine(['has_decision' => true, 'issued' => ['ics'], 'can_ics' => true])['href']);
        $this->assertSame('#decision', NextStepRule::forPropertyLine(['can_decide' => true])['href']);
        $this->assertSame('#documents', NextStepRule::forPropertyLine(['has_decision' => true, 'missing' => ['par', 'sub_par'], 'can_par' => true])['href']);
        $this->assertSame('next_line', NextStepRule::forPropertyLine(['has_decision' => true, 'band' => 'below', 'can_decide' => true, 'next_item_id' => 7])['key']);
        $this->assertNull(NextStepRule::forPropertyLine(['has_decision' => true, 'can_decide' => true]));
    }

    public function test_property_list_counts_the_lines(): void
    {
        $this->assertSame('property_lines', NextStepRule::forPropertyList(['waiting' => 3, 'tab' => 'done'])['key']);
        $this->assertNull(NextStepRule::forPropertyList(['waiting' => 0]));
    }

    public function test_review_queue_puts_open_reviews_first_and_waits_for_property(): void
    {
        $this->assertSame('continue_review', NextStepRule::forReviewQueue(['can_review_payment' => true, 'open' => 1, 'ready' => 2])['key']);
        $this->assertSame('start_review', NextStepRule::forReviewQueue(['can_review_payment' => true, 'ready' => 2])['key']);
        $this->assertSame('waiting_property', NextStepRule::forReviewQueue(['can_review_payment' => true, 'blocked' => 1])['key']);
        $this->assertNull(NextStepRule::forReviewQueue(['open' => 1]));
    }

    public function test_dv_list_gives_one_step_per_person(): void
    {
        $this->assertSame('mark_disbursed', NextStepRule::forDvList(['can_disburse_dv' => true, 'to_pay' => 1, 'can_receive_dv' => true, 'to_receive' => 2])['key']);
        $this->assertSame('confirm_receipt', NextStepRule::forDvList(['can_receive_dv' => true, 'to_receive' => 2])['key']);
        $this->assertSame('record_handover', NextStepRule::forDvList(['can_handover' => true, 'to_handover' => 1])['key']);
        $this->assertSame('reopen_dv', NextStepRule::forDvList(['can_prepare_dv' => true, 'to_reopen' => 1])['key']);
        $this->assertNull(NextStepRule::forDvList(['to_pay' => 5]));
    }

    public function test_dv_page_reuses_the_dv_steps_without_a_link(): void
    {
        $step = NextStepRule::forDvPage(['dv_id' => 5, 'dv_status' => 'draft', 'dv_printed' => true, 'can_prepare_dv' => true]);
        $this->assertSame('send_dv', $step['key']);
        $this->assertSame('#print-send', $step['href']);
        $this->assertSame('#print-send', NextStepRule::forDvPage(['dv_id' => 5, 'dv_status' => 'draft', 'can_prepare_dv' => true])['href']);
        $this->assertSame('#finance-card', NextStepRule::forDvPage(['dv_id' => 5, 'dv_status' => 'returned', 'can_prepare_dv' => true])['href']);
        $this->assertStringContainsString('only after the DV is printed', NextStepRule::forDvPage(['dv_id' => 5, 'dv_status' => 'draft', 'can_prepare_dv' => true])['message']);
        $this->assertNull(NextStepRule::forDvPage(['dv_id' => 5, 'dv_status' => 'voided', 'can_prepare_dv' => true]));
    }

    // ---- Step 8.1a: Flow A, termination requests -----------------------------------------

    public function test_term_an_open_request_asks_the_initiator_to_verify_then_send_it(): void
    {
        $verify = NextStepRule::resolve('verified', ['can_initiate_termination' => true, 'termination_stage' => 'received', 'can_encode' => true]);
        $send = NextStepRule::resolve('verified', ['can_initiate_termination' => true, 'termination_stage' => 'verified']);

        $this->assertSame('verify_termination', $verify['key']);
        $this->assertSame('action', $verify['tone']);
        $this->assertSame('termination', $verify['tab']);
        $this->assertSame('send_termination', $send['key']);
        $this->assertSame('termination', $send['tab']);
    }

    public function test_term_people_without_cancel_initiate_keep_their_normal_step(): void
    {
        $normal = NextStepRule::resolve('verified', ['can_encode' => true, 'has_deliveries' => false]);
        $withRequest = NextStepRule::resolve('verified', ['can_encode' => true, 'has_deliveries' => false, 'termination_stage' => 'received']);

        $this->assertSame($normal, $withRequest);
    }

    public function test_term_waiting_for_approval_asks_the_decider_and_tells_the_initiator_to_wait(): void
    {
        $decider = NextStepRule::resolve('for_termination_approval', ['can_decide_termination' => true, 'termination_stage' => 'for_approval']);
        $initiator = NextStepRule::resolve('for_termination_approval', ['can_initiate_termination' => true, 'termination_stage' => 'for_approval']);
        $both = NextStepRule::resolve('for_termination_approval', ['can_initiate_termination' => true, 'can_decide_termination' => true, 'termination_stage' => 'for_approval']);

        $this->assertSame('record_termination_decision', $decider['key']);
        $this->assertSame('termination', $decider['tab']);
        $this->assertSame('waiting_authority', $initiator['key']);
        $this->assertSame('wait', $initiator['tone']);
        $this->assertSame('record_termination_decision', $both['key']);
        $this->assertNull(NextStepRule::resolve('for_termination_approval', ['can_verify' => true]));
        // A PO in this status without a request (old dummy data): no banner, not even "waiting".
        $this->assertNull(NextStepRule::resolve('for_termination_approval', ['can_initiate_termination' => true, 'can_decide_termination' => true]));
    }

    // ---- Step 8.1b: Flow A, Legal, Notice of Termination, finalize ------------------------

    public function test_term_approved_request_asks_the_initiator_to_send_it_to_legal(): void
    {
        $step = NextStepRule::resolve('for_termination', ['can_initiate_termination' => true, 'termination_stage' => 'approved']);

        $this->assertSame('send_to_legal', $step['key']);
        $this->assertSame('termination', $step['tab']);
        // A decider who cannot initiate has nothing to do before Legal was asked.
        $this->assertNull(NextStepRule::resolve('for_termination', ['can_decide_termination' => true, 'termination_stage' => 'approved']));
    }

    public function test_term_with_legal_asks_for_the_notice_then_for_the_finalize(): void
    {
        $facts = ['can_decide_termination' => true, 'termination_stage' => 'with_legal'];

        $this->assertSame('upload_notice', NextStepRule::resolve('for_termination', $facts)['key']);
        $this->assertSame('finalize_termination', NextStepRule::resolve('for_termination', [...$facts, 'termination_has_notice' => true])['key']);
    }

    public function test_term_with_legal_tells_a_initiator_without_decide_to_wait(): void
    {
        $wait = NextStepRule::resolve('for_termination', ['can_initiate_termination' => true, 'termination_stage' => 'with_legal']);

        $this->assertSame('waiting_legal', $wait['key']);
        $this->assertSame('wait', $wait['tone']);
    }

    public function test_term_for_termination_without_a_request_or_permission_has_no_banner(): void
    {
        $this->assertNull(NextStepRule::resolve('for_termination', ['can_initiate_termination' => true, 'can_decide_termination' => true]));
        $this->assertNull(NextStepRule::resolve('for_termination', ['can_encode' => true, 'termination_stage' => 'with_legal']));
    }
}
