<?php

use App\Enums\Permission;
use App\Mail\TestMail;
use App\Models\Setting;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

test('a test mail can be sent to the signed-in user by default', function () {
    Mail::fake();
    $this->actingAs(superAdmin(['name' => 'Kiss Anna', 'email' => 'anna@example.com']));

    Livewire::test('pages::system-settings.index-page', ['group' => 'mail'])
        ->assertSet('testMailRecipient', 'anna@example.com')
        ->call('sendTestMail')
        ->assertHasNoErrors();

    Mail::assertSent(TestMail::class, fn (TestMail $mail): bool => $mail->hasTo('anna@example.com') && $mail->sentBy === 'Kiss Anna');
    Mail::assertNothingQueued();
});

test('the test mail recipient can be changed and must be an email address', function () {
    Mail::fake();
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page', ['group' => 'mail'])
        ->set('testMailRecipient', 'not-an-email')
        ->call('sendTestMail')
        ->assertHasErrors(['testMailRecipient' => 'email'])
        ->set('testMailRecipient', 'other@example.com')
        ->call('sendTestMail')
        ->assertHasNoErrors();

    Mail::assertSent(TestMail::class, 1);
    Mail::assertSent(TestMail::class, fn (TestMail $mail): bool => $mail->hasTo('other@example.com'));
});

test('a sending failure is shown on the page', function () {
    $this->actingAs(superAdmin());
    Setting::setValue('mail.host', '127.0.0.1');
    Setting::setValue('mail.port', 1);
    Setting::setValue('mail.encryption', 'none');

    Livewire::test('pages::system-settings.index-page', ['group' => 'mail'])
        ->call('sendTestMail')
        ->assertHasErrors(['testMailRecipient'])
        ->assertSee(__('system_settings.test_mail.failed', ['error' => '']));
});

test('the test mail form is only on the mail tab', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page')
        ->assertDontSee(__('system_settings.test_mail.send'))
        ->call('selectGroup', 'mail')
        ->assertSee(__('system_settings.test_mail.send'));
});

test('users who may only view settings cannot send test mails', function () {
    Mail::fake();
    $this->actingAs(userWithPermissions(Permission::SettingsView));

    Livewire::test('pages::system-settings.index-page', ['group' => 'mail'])
        ->assertDontSee(__('system_settings.test_mail.send'))
        ->call('sendTestMail')
        ->assertForbidden();

    Mail::assertNothingSent();
});

test('the test mail names the site and the sender', function () {
    Setting::setValue('site.name', 'Mailbat Pro');

    $mail = new TestMail(sentBy: 'Kiss Anna');

    $mail->assertHasSubject(__('system_settings.test_mail.mail.subject', ['site' => 'Mailbat Pro']));
    $mail->assertSeeInHtml(__('system_settings.test_mail.mail.heading'));
    $mail->assertSeeInHtml('Kiss Anna');
});
