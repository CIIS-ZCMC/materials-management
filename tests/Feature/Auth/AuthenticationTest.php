<?php

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Features;

test('login screen can be rendered', function () {
    $response = $this->get(route('login'));

    $response->assertOk();
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create(['employee_no' => 'EMP-0001']);

    $response = $this->post(route('login.store'), [
        'employee_no' => $user->employee_no,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('users with two factor enabled are redirected to two factor challenge', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->withTwoFactor()->create();

    $response = $this->post(route('login'), [
        'employee_no' => $user->employee_no,
        'password' => 'password',
    ]);

    $response->assertRedirect(route('two-factor.login'));
    $response->assertSessionHas('login.id', $user->id);
    $this->assertGuest();
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create(['employee_no' => 'EMP-0001']);

    $this->post(route('login.store'), [
        'employee_no' => $user->employee_no,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create(['employee_no' => 'EMP-0001']);

    $response = $this->actingAs($user)->post(route('logout'));

    $response->assertRedirect(route('home'));

    $this->assertGuest();
});

test('users are rate limited', function () {
    $user = User::factory()->create(['employee_no' => 'EMP-0001']);

    // The login limiter is keyed by the lower-case employee number and the IP (FortifyServiceProvider::configureRateLimiting).
    RateLimiter::increment(md5('login'.implode('|', [strtolower($user->employee_no), '127.0.0.1'])), amount: 5);

    $response = $this->post(route('login.store'), [
        'employee_no' => $user->employee_no,
        'password' => 'wrong-password',
    ]);

    $response->assertTooManyRequests();
});
