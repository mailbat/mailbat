<?php

use App\Models\User;

test('the desktop sidebar is open by default', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-desktop-closed ', false)
        ->assertSee('isDesktopSidebarOpen: true', false);
});

test('the desktop sidebar remembers when it was closed', function () {
    $this->actingAs(User::factory()->create());

    $this->withUnencryptedCookie('sidebar_desktop_open', 'false')
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-desktop-closed ', false)
        ->assertSee('isDesktopSidebarOpen: false', false);
});

test('the settings group links the profile settings for every user', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSeeInOrder([__('Settings'), __('Profile settings')])
        ->assertSee(route('profile.edit'));
});
