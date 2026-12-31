<?php

use App\Models\Supplier;
use App\Models\SupplierEvaluation;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(fn () => $this->seed(RolePermissionSeeder::class));

function eval_user(): User
{
    return tap(User::factory()->create(), fn (User $u) => $u->givePermissionTo('evaluations.manage'));
}

it('is closed to people without the permission', function () {
    $this->actingAs(User::factory()->create())->get('/evaluations')->assertForbidden();
});

it('makes a draft, asks for all three lines, then numbers and locks it', function () {
    $supplier = Supplier::factory()->create();
    $this->actingAs(eval_user())->post('/evaluations', ['supplier_id' => $supplier->id, 'period_from' => '2026-01-01', 'period_to' => '2026-12-31'])->assertSessionHasNoErrors();

    $e = SupplierEvaluation::query()->sole();
    $url = "/evaluations/{$e->id}";
    expect($e->suggested['quality']['key'])->toBeNull();

    $this->get($url)->assertOk();
    $this->post("$url/finalize")->assertSessionHasErrors('finalize');

    $this->patch($url, ['evaluation_date' => '2026-01-02', 'evaluator_name' => 'TESTER', 'choices' => ['quality' => 'a', 'timeliness' => 'b', 'service' => 'a']])->assertSessionHasNoErrors();
    $this->post("$url/finalize")->assertSessionHasNoErrors();

    $e->refresh();
    expect($e->total())->toBe(95)->and($e->rating())->toBe('Excellent')->and($e->series_number)->toMatch('/^SPES-\d{4}-001$/');

    $this->patch($url, ['evaluation_date' => '2026-01-02', 'choices' => ['quality' => 'd']])->assertSessionHasErrors('finalize');
    $this->delete($url)->assertSessionHasErrors('finalize');
    $this->get("$url/print")->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('asks for a remark when a suggested line is changed', function () {
    $supplier = Supplier::factory()->create();
    $this->actingAs(eval_user())->post('/evaluations', ['supplier_id' => $supplier->id, 'period_from' => '2026-01-01', 'period_to' => '2026-12-31']);
    $e = SupplierEvaluation::query()->sole();
    $e->forceFill(['suggested' => array_replace_recursive($e->suggested, ['quality' => ['key' => 'a']])])->save();

    $this->patch("/evaluations/{$e->id}", ['evaluation_date' => '2026-01-02', 'choices' => ['quality' => 'b']])->assertSessionHasErrors('remarks.quality');
});

it('searches, filters and sorts the list', function () {
    $user = eval_user();
    $this->actingAs($user);

    foreach (['ALPHA TRADING' => 'a', 'BETA SUPPLY' => 'd'] as $name => $quality) {
        $supplier = Supplier::factory()->create(['name' => $name]);
        $this->post('/evaluations', ['supplier_id' => $supplier->id, 'period_from' => '2026-01-01', 'period_to' => '2026-12-31']);
        $e = SupplierEvaluation::query()->latest('id')->first();
        $this->patch("/evaluations/{$e->id}", ['evaluation_date' => '2026-01-02', 'choices' => ['quality' => $quality, 'timeliness' => 'a', 'service' => 'a']]);
    }

    $names = fn (string $query) => collect($this->get('/evaluations?'.$query)->viewData('page')['props']['evaluations']['data'])->pluck('supplier')->all();

    expect($names(''))->toBe(['BETA SUPPLY', 'ALPHA TRADING'])
        ->and($names('sort=highest'))->toBe(['ALPHA TRADING', 'BETA SUPPLY'])
        ->and($names('search=alp'))->toBe(['ALPHA TRADING'])
        ->and($names('rating=Excellent'))->toBe(['ALPHA TRADING'])
        ->and($names('status=final'))->toBe([])
        ->and($names('sort=nonsense&rating=x'))->toHaveCount(2);
});
