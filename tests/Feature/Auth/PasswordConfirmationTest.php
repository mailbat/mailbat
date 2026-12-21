<?php

use App\Models\User;

test('confirm password screen can be rendered', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('password.confirm'));

    $response->assertOk()
        ->assertSee('<title>'.__('confirm_password.title'), false)
        ->assertSee(__('confirm_password.description'));
});

test('a wrong password is shown as an error on the confirm password screen', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->from(route('password.confirm'))
        ->followingRedirects()
        ->post(route('password.confirm.store'), ['password' => 'wrong-password']);

    $response->assertOk()
        ->assertSee(__('The provided password was incorrect.'))
        ->assertDontSee('The provided password was incorrect.');
});
