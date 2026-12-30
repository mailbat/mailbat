<?php

use App\Enums\Permission;
use App\Mail\CampaignMail;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;

beforeEach(function () {
    Mail::fake();
});

function testMailEditorFor(CampaignEmail $email): Testable
{
    return Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $email->campaign, 'email' => $email]);
}

test('the email as it is in the editor goes to the given addresses, marked as a test', function () {
    $user = userWithPermissions(Permission::CampaignsView, Permission::CampaignsUpdate);
    $user->update(['email' => 'me@example.com']);
    $this->actingAs($user);
    $email = CampaignEmail::factory()->create(['subject' => 'Welcome', 'body' => 'Saved text']);

    testMailEditorFor($email)
        ->assertSet('testRecipients', 'me@example.com')
        ->set('subject', 'Welcome back')
        ->set('body', 'Unsaved text')
        ->set('testRecipients', 'Me@Example.com, colleague@example.com; me@example.com')
        ->call('sendTestMail')
        ->assertHasNoErrors()
        ->assertDispatched('close-modal', name: 'test-mail');

    Mail::assertSent(CampaignMail::class, function (CampaignMail $mail): bool {
        $rendered = $mail->render();

        return $mail->hasTo('me@example.com')
            && $mail->hasTo('colleague@example.com')
            && count($mail->to) === 2
            && $mail->isPreview()
            && $mail->envelope()->subject === __('campaigns.test_mail.subject_prefix').' Welcome back'
            && str_contains($rendered, 'Unsaved text')
            && ! str_contains($rendered, '/t/open/');
    });
    // Sending a test saves nothing.
    expect($email->fresh()->body)->toBe('Saved text');
});

test('the addresses are validated', function (string $recipients, string $error) {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create();

    testMailEditorFor($email)
        ->set('testRecipients', $recipients)
        ->call('sendTestMail')
        ->assertHasErrors('testRecipients')
        ->assertSee($error);

    Mail::assertNothingSent();
})->with([
    'empty' => ['  ', ''],
    'invalid' => ['me@example.com, not-an-address', fn (): string => __('campaigns.test_mail.invalid_address', ['address' => 'not-an-address'])],
    'too many' => ['a@example.com, b@example.com, c@example.com, d@example.com, e@example.com, f@example.com', ''],
]);

test('an email without a subject is not sent', function () {
    $this->actingAs(superAdmin());

    testMailEditorFor(CampaignEmail::factory()->create())
        ->set('subject', ' ')
        ->call('sendTestMail')
        ->assertHasErrors('testRecipients')
        ->assertSee(__('campaigns.test_mail.subject_required'));

    Mail::assertNothingSent();
});

test('test emails need the update permission, but a sent email can still be tested', function () {
    $email = CampaignEmail::factory()->create();

    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    testMailEditorFor($email)
        ->assertDontSeeHtml('data-test="open-test-mail"')
        ->call('sendTestMail')
        ->assertForbidden();
    Mail::assertNothingSent();

    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create(['type' => 'broadcast', 'status' => 'active', 'started_at' => now()]);
    $sentEmail = CampaignEmail::factory()->for($campaign)->create(['dispatched_at' => now()]);

    testMailEditorFor($sentEmail)
        ->assertSeeHtml('data-test="open-test-mail"')
        ->call('sendTestMail')
        ->assertHasNoErrors();
    Mail::assertSent(CampaignMail::class);
});

test('a user can send only a few test emails in a row', function () {
    $user = superAdmin();
    $this->actingAs($user);
    $editor = testMailEditorFor(CampaignEmail::factory()->create());

    foreach (range(1, 10) as $attempt) {
        $editor->call('sendTestMail')->assertHasNoErrors();
    }

    $editor->call('sendTestMail')->assertHasErrors('testRecipients');
    Mail::assertSentCount(10);

    // The error goes away with the next successful send.
    RateLimiter::clear('campaign-test-mail:'.$user->id);
    $editor->call('sendTestMail')->assertHasNoErrors();
    Mail::assertSentCount(11);
});

test('a sending error is shown', function () {
    $this->actingAs(superAdmin());
    Mail::shouldReceive('to->send')->andThrow(new TransportException('Connection refused'));

    testMailEditorFor(CampaignEmail::factory()->create())
        ->call('sendTestMail')
        ->assertHasErrors('testRecipients')
        ->assertSee(__('campaigns.test_mail.failed', ['error' => 'Connection refused']));
});
