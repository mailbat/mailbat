<?php

use App\Enums\CampaignType;
use App\Mail\CampaignMail;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;

/**
 * A sent email of a broadcast in the public archive.
 *
 * @param  array<string, mixed>  $attributes
 */
function archivedEmail(array $attributes = []): CampaignEmail
{
    $campaign = Campaign::factory()->create(['type' => CampaignType::Broadcast, 'in_public_archive' => true]);

    return CampaignEmail::factory()->for($campaign)->create(['format' => 'markdown', 'dispatched_at' => now(), ...$attributes]);
}

function archiveUrl(CampaignEmail $email): string
{
    return route('archive.show', ['campaign' => $email->campaign, 'email' => $email->id]);
}

test('the archive lists the sent emails of the broadcasts put in it, newest first', function () {
    archivedEmail(['subject' => 'March news', 'dispatched_at' => now()->subMonth()]);
    archivedEmail(['subject' => 'April news', 'dispatched_at' => now()]);
    archivedEmail(['subject' => 'Not sent yet', 'dispatched_at' => null]);
    $hidden = Campaign::factory()->create(['type' => CampaignType::Broadcast, 'in_public_archive' => false]);
    CampaignEmail::factory()->for($hidden)->create(['subject' => 'Not archived', 'dispatched_at' => now()]);
    $drip = Campaign::factory()->create(['type' => CampaignType::Drip, 'in_public_archive' => true]);
    CampaignEmail::factory()->for($drip)->create(['subject' => 'Drip email', 'dispatched_at' => now()]);

    $response = $this->get(route('archive.index'));

    $response->assertOk()
        ->assertSeeInOrder(['April news', 'March news'])
        ->assertDontSee('Not sent yet')
        ->assertDontSee('Not archived')
        ->assertDontSee('Drip email')
        ->assertHeader('X-Frame-Options', 'DENY');
});

test('an empty archive says so', function () {
    $this->get(route('archive.index'))->assertOk()->assertSee(__('campaigns.archive.empty'));
});

test('an archived email is shown personalised for nobody, without the links of a recipient', function () {
    $email = archivedEmail([
        'subject' => 'News for {{ first_name|our readers }}',
        'body' => "Hello {{ first_name|dear reader }}{{ last_name }}!\n\n[Shop](https://example.com/shop?email={{email}})",
    ]);

    $response = $this->get(archiveUrl($email));

    $response->assertOk()
        ->assertSee('Hello dear reader!')
        ->assertSee('href="https://example.com/shop?email="', false)
        ->assertDontSee('{{', false)
        ->assertDontSee(__('subscriptions.unsubscribe.mail.link'))
        ->assertDontSee(__('subscriptions.preferences.mail.link'))
        ->assertDontSee(__('campaigns.web_view.link'))
        ->assertDontSee('/t/open/', false)
        ->assertDontSee('/t/click/', false)
        ->assertHeader('Content-Security-Policy', CampaignMail::BROWSER_CONTENT_SECURITY_POLICY);
    $this->get(route('archive.index'))->assertSee('News for our readers');
});

test('the archive shows the winning subject of a subject test', function () {
    archivedEmail(['subject' => 'Subject A', 'alternative_subjects' => ['Subject B'], 'winning_subject_variant' => 1]);

    $this->get(route('archive.index'))->assertSee('Subject B')->assertDontSee('Subject A');
});

test('an email that is not in the archive is not found', function (CampaignEmail $email) {
    $this->get(archiveUrl($email))->assertNotFound();
})->with([
    'not sent yet' => fn () => archivedEmail(['dispatched_at' => null]),
    'campaign not archived' => fn () => tap(archivedEmail(), fn (CampaignEmail $email) => $email->campaign->update(['in_public_archive' => false])),
    'drip campaign' => fn () => tap(archivedEmail(), fn (CampaignEmail $email) => $email->campaign->update(['type' => CampaignType::Drip])),
]);

test('an email is not found under another campaign', function () {
    $email = archivedEmail();
    $other = archivedEmail();

    $this->get(route('archive.show', ['campaign' => $other->campaign, 'email' => $email->id]))->assertNotFound();
});

test('a sent email still carries the unsubscribe and preferences links', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create(['format' => 'text', 'body' => 'Hello']);

    (new CampaignMail($email, $recipient))
        ->assertSeeInText($recipient->subscriber->unsubscribeUrl($email))
        ->assertSeeInText($recipient->subscriber->preferencesUrl());
});
