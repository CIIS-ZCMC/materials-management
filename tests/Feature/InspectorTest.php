<?php

use App\Models\Inspector;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

/*
| Step R.5: the inspector list. Every name here is made up.
*/

beforeEach(fn () => $this->seed(RolePermissionSeeder::class));

function insp_encoder(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo('delivery.encode');

    return $user;
}

test('the list is only for people who record deliveries', function () {
    $this->actingAs(User::factory()->create())->get('/inspectors')->assertForbidden();
    $this->actingAs(insp_encoder())->get('/inspectors')->assertOk();
});

test('an inspector can be added, edited and deactivated', function () {
    $this->actingAs(insp_encoder());

    $this->post('/inspectors', ['name' => 'TESTER ONE', 'area' => 'Test Ward'])->assertRedirect('/inspectors');
    $inspector = Inspector::query()->firstOrFail();

    $this->put("/inspectors/{$inspector->id}", ['name' => 'TESTER ONE', 'area' => 'Other Ward'])->assertRedirect('/inspectors');
    $this->patch("/inspectors/{$inspector->id}/active", ['active' => false]);

    expect($inspector->refresh()->area)->toBe('Other Ward')
        ->and($inspector->is_active)->toBeFalse();
});

test('the same name cannot be added twice', function () {
    Inspector::query()->create(['name' => 'TESTER ONE']);

    $this->actingAs(insp_encoder())->post('/inspectors', ['name' => 'TESTER ONE'])->assertSessionHasErrors('name');
});

test('inspectors.manage opens the list without the right to record deliveries', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('inspectors.manage');

    $this->actingAs($user)->get('/inspectors')->assertOk();
    $this->post('/inspectors', ['name' => 'TESTER TWO'])->assertRedirect('/inspectors');

    expect($user->can('delivery.encode'))->toBeFalse();
});
