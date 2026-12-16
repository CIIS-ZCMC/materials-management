<?php

use App\Models\User;
use App\Support\MmsAccess;
use Database\Seeders\RolePermissionSeeder;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

/*
| Step 6.4 (part C): one person may hold two jobs (for example Encoder and PO Reviewer).
|   - MmsAccess::jobLabel() lists EVERY job whose permissions the person holds, in config order, joined with " + ";
|   - the admin saves the permissions of both jobs together and the list shows both;
|   - the guard of decision 15 stays: a user with users.manage but not roles.manage cannot change permissions.
| The preset BUTTONS (toggle on and off, Clear) are React and are checked by hand (see "Step 6.4 checks").
| Helper names start with "ujob_". Written without running PHP in the writing session: if the first run shows a small
| error in a test, paste it.
*/

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

// ---- helpers ---------------------------------------------------------------------------------------

function ujob_admin(): User
{
    $user = User::factory()->create();
    $user->assignRole(MmsAccess::ADMIN_ROLE);

    return $user;
}

function ujob_staff(): User
{
    $user = User::factory()->create();
    $user->assignRole(MmsAccess::BASE_ROLE);

    return $user;
}

/** @param  list<string>  $presets */
function ujob_permissions(array $presets): array
{
    $permissions = [];

    foreach ($presets as $preset) {
        $permissions = array_merge($permissions, config("mms_access.job_presets.{$preset}.permissions"));
    }

    return array_values(array_unique($permissions));
}

/** What the admin form sends when it saves a person: the details, the role and the DIRECT permissions. @param  list<string>  $permissions */
function ujob_payload(User $target, array $permissions): array
{
    return [
        'employee_no' => 'EMP-'.$target->id,
        'name' => $target->name,
        'email' => $target->email,
        'role' => MmsAccess::BASE_ROLE,
        'permissions' => $permissions,
    ];
}

function ujob_label_in_list(User $viewer, User $target): ?string
{
    $response = test()->actingAs($viewer)->get(route('admin.users.index'))->assertOk();

    $rows = collect($response->viewData('page')['props']['users']['data'] ?? []);
    $row = $rows->first(fn ($row) => (int) ($row['id'] ?? 0) === (int) $target->id);

    expect($row)->not->toBeNull('the user is missing from the admin users list');

    return $row['job'] ?? null;
}

// ---- the Job label ---------------------------------------------------------------------------------

it('ujob_ gives no label for no job, the plain label for one job, and every job joined with " + " for two', function () {
    $presets = MmsAccess::presets();
    $base = MmsAccess::rolePermissions(MmsAccess::BASE_ROLE);

    expect(MmsAccess::jobLabel([], $presets, $base))->toBeNull()
        ->and(MmsAccess::jobLabel(ujob_permissions(['encoder']), $presets, $base))->toBe('Encoder')
        ->and(MmsAccess::jobLabel(ujob_permissions(['po-reviewer']), $presets, $base))->toBe('PO Reviewer')
        ->and(MmsAccess::jobLabel(ujob_permissions(['encoder', 'po-reviewer']), $presets, $base))->toBe('PO Reviewer + Encoder')
        // Only part of a job is not that job.
        ->and(MmsAccess::jobLabel(['delivery.encode'], $presets, $base))->toBeNull();
});

// ---- the admin saves two jobs ----------------------------------------------------------------------

it('ujob_ saves the permissions of two jobs together and the list shows both jobs', function () {
    $admin = ujob_admin();
    $target = ujob_staff();

    $this->actingAs($admin)
        ->put(route('admin.users.update', $target), ujob_payload($target, ujob_permissions(['encoder', 'po-reviewer'])))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.users.index'));

    $target = $target->fresh();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect($target->can('delivery.encode'))->toBeTrue()
        ->and($target->can('delivery.update-items'))->toBeTrue()
        ->and(ujob_label_in_list($admin, $target))->toBe('PO Reviewer + Encoder')
        ->and(Activity::query()->where('log_name', 'users')->where('event', 'access_changed')->count())->toBe(1);
});

it('ujob_ keeps the other job when one job is taken away', function () {
    $admin = ujob_admin();
    $target = ujob_staff();
    $target->givePermissionTo(ujob_permissions(['encoder', 'po-reviewer']));

    $this->actingAs($admin)
        ->put(route('admin.users.update', $target), ujob_payload($target, ujob_permissions(['po-reviewer'])))
        ->assertSessionHasNoErrors();

    $target = $target->fresh();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect($target->can('delivery.update-items'))->toBeTrue()
        ->and($target->can('delivery.encode'))->toBeFalse()
        ->and(ujob_label_in_list($admin, $target))->toBe('PO Reviewer');
});

it('ujob_ still refuses a permission change from a user who has users.manage but not roles.manage', function () {
    $manager = ujob_staff();
    $manager->givePermissionTo('users.manage');
    $target = ujob_staff();

    $this->actingAs($manager)
        ->put(route('admin.users.update', $target), ujob_payload($target, ujob_permissions(['encoder', 'po-reviewer'])))
        ->assertForbidden();

    expect($target->fresh()->getDirectPermissions())->toHaveCount(0);
});