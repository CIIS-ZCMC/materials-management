<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/*
| Step 9.1c pass 2: the list pages send the next_step prop. With an empty database there is nothing to do, so it is null.
|   php artisan test --filter=NextStepPagesTest
*/
class NextStepPagesTest extends TestCase
{
    use RefreshDatabase;

    private function person(array $permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }

        return $user;
    }

    private function assertQuiet(array $permissions, string $url): void
    {
        $this->actingAs($this->person($permissions))
            ->get($url)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('next_step', null));
    }

    public function test_property_list_sends_the_prop(): void
    {
        $this->assertQuiet(['equipment.decide'], '/property-documents');
    }

    public function test_review_queue_sends_the_prop(): void
    {
        $this->assertQuiet(['dv.review-checklist'], '/dv-finance');
    }

    public function test_dv_list_sends_the_prop(): void
    {
        $this->assertQuiet(['finance.receive'], '/dv-finance/vouchers');
    }
}
