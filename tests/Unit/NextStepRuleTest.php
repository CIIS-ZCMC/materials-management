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
        $this->assertSame('waiting_admin', $waiting['key']);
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
        $this->assertSame('Fix the returned DV', $returned['title']);
        $this->assertSame('generate_dv', $ready['key']);
        $this->assertSame('/payment-reviews/9', $ready['href']);
        $this->assertSame('continue_review', $open['key']);
        $this->assertSame('start_review', $start['key']);
        $this->assertStringContainsString('2 deliveries', $start['message']);
        $this->assertNull($start['tab']);
        $this->assertNull($start['href']);
    }

    public function test_a_printed_draft_dv_is_ready_to_send_but_an_unprinted_one_is_not(): void
    {
        $printed = NextStepRule::resolve('verified', ['can_prepare_dv' => true, 'dv_id' => 5, 'dv_status' => 'draft', 'dv_printed' => true]);
        $unprinted = NextStepRule::resolve('verified', ['can_prepare_dv' => true, 'dv_id' => 5, 'dv_status' => 'draft', 'dv_printed' => false]);
        $returned = NextStepRule::resolve('verified', ['can_prepare_dv' => true, 'dv_id' => 5, 'dv_status' => 'returned', 'dv_printed' => true]);

        $this->assertSame('send_dv', $printed['key']);
        $this->assertSame('/dv-finance/vouchers/5', $printed['href']);
        $this->assertSame('finish_dv', $unprinted['key']);
        $this->assertSame('finish_dv', $returned['key']);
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

    public function test_other_statuses_have_no_next_step(): void
    {
        foreach (['for_termination_approval', 'for_termination', 'cancelled', 'terminated', 'unknown'] as $status) {
            $this->assertNull(NextStepRule::resolve($status, ['can_encode' => true, 'can_verify' => true, 'can_upload' => true]));
        }
    }
}
