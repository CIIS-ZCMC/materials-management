<?php

namespace Tests\Unit;

use App\Enums\DeliveryProgress;
use App\Enums\DeliveryTiming;
use App\Support\PoTiming;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

/*
| Step 8.3a. PoTiming::compute() and ::badge() are pure: no database, no Laravel. Run:
|   php artisan test --filter=PoTimingTest
| "Today" is 2026-12-01 in Asia/Manila. Days are calendar days.
*/
class PoTimingTest extends TestCase
{
    private function today(): Carbon
    {
        return Carbon::parse('2026-12-01 00:00:00', 'Asia/Manila');
    }

    public function test_no_due_date_gives_nothing(): void
    {
        $this->assertNull(PoTiming::compute(null, DeliveryProgress::NotDelivered, $this->today(), 7));
        $this->assertNull(PoTiming::compute('', null, $this->today(), 7));
    }

    public function test_a_fully_delivered_po_is_never_late(): void
    {
        $this->assertNull(PoTiming::compute('2026-11-01', DeliveryProgress::Full, $this->today(), 7));
    }

    public function test_on_the_due_date_and_before_it_the_po_is_on_time(): void
    {
        $onDay = PoTiming::compute('2026-12-01', DeliveryProgress::Partial, $this->today(), 7);
        $this->assertSame(0, $onDay['days_late']);
        $this->assertSame(0, $onDay['days_until_due']);
        $this->assertSame(DeliveryTiming::OnTime, $onDay['timing']);
        $this->assertNull(PoTiming::badge($onDay));

        $before = PoTiming::compute('2026-12-05', null, $this->today(), 7);
        $this->assertSame(-4, $before['days_late']);
        $this->assertSame(4, $before['days_until_due']);
        $this->assertSame(DeliveryTiming::OnTime, $before['timing']);
    }

    public function test_one_day_late_is_overdue(): void
    {
        $result = PoTiming::compute('2026-11-30', DeliveryProgress::NotDelivered, $this->today(), 7);

        $this->assertSame(1, $result['days_late']);
        $this->assertSame(DeliveryTiming::Overdue, $result['timing']);
        $this->assertSame(['value' => 'overdue', 'label' => 'Overdue', 'days_late' => 1], PoTiming::badge($result));
    }

    public function test_with_no_grace_value_nothing_is_ever_past_grace(): void
    {
        $result = PoTiming::compute('2026-10-01', null, $this->today(), null);

        $this->assertSame(61, $result['days_late']);
        $this->assertSame(DeliveryTiming::Overdue, $result['timing']);
    }

    public function test_grace_of_3_days(): void
    {
        // Exactly at the end of the grace period: still Overdue.
        $this->assertSame(DeliveryTiming::Overdue, PoTiming::compute('2026-11-28', null, $this->today(), 3)['timing']);
        // One day more: past grace.
        $past = PoTiming::compute('2026-11-27', null, $this->today(), 3);
        $this->assertSame(4, $past['days_late']);
        $this->assertSame(DeliveryTiming::PastGrace, $past['timing']);
        $this->assertSame('past_grace', PoTiming::badge($past)['value']);
    }

    public function test_grace_of_7_days(): void
    {
        $this->assertSame(DeliveryTiming::Overdue, PoTiming::compute('2026-11-24', null, $this->today(), 7)['timing']); // 7 days
        $this->assertSame(DeliveryTiming::PastGrace, PoTiming::compute('2026-11-23', null, $this->today(), 7)['timing']); // 8 days
    }

    public function test_a_date_with_a_time_part_still_counts_whole_days(): void
    {
        $this->assertSame(2, PoTiming::compute('2026-11-29 00:00:00', null, $this->today(), 7)['days_late']);
    }

    public function test_the_time_of_day_of_today_does_not_change_the_count(): void
    {
        $evening = Carbon::parse('2026-12-01 23:30:00', 'Asia/Manila');

        $this->assertSame(2, PoTiming::compute('2026-11-29', null, $evening, 7)['days_late']);
    }
}
