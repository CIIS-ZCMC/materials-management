<?php

// The home page is a redirect to the login page (routes/web.php: Route::redirect('/', '/login')).
test('home redirects to the login page', function () {
    $response = $this->get(route('home'));

    $response->assertRedirect(route('login', absolute: false));
});
