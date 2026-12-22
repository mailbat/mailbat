<?php

use App\Models\User;

test('there is no registration page: users come from the setup and from invitations', function () {
    $this->get('/register')->assertNotFound();
});

test('an account cannot be registered', function () {
    $this->post('/register', [
        'name' => 'John Doe',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertNotFound();

    $this->assertGuest();
    expect(User::query()->where('email', 'test@example.com')->exists())->toBeFalse();
});
