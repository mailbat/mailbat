<?php

use App\Enums\CampaignStatus;
use App\Enums\SettingField;
use App\Mail\CampaignMail;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\Setting;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

function openTrackingUrl(CampaignDelivery $delivery): string
{
    return URL::signedRoute('campaigns.track.open', [
        'recipient' => $delivery->campaign_recipient_id,
        'email' => $delivery->campaign_email_id,
    ]);
}

test('every campaign email carries a signed tracking image for its recipient', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create();
    $trackingUrl = URL::signedRoute('campaigns.track.open', ['recipient' => $recipient->id, 'email' => $email->id]);

    (new CampaignMail($email, $recipient))->assertSeeInHtml('<img src="'.e($trackingUrl).'" width="1" height="1"', false);
});

test('loading the image records the first opening and counts every one', function () {
    $this->freezeSecond();
    $delivery = CampaignDelivery::factory()->create();

    $this->get(openTrackingUrl($delivery))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/gif');

    $openedAt = now();
    $this->travel(2)->hours();
    $this->get(openTrackingUrl($delivery))->assertOk();

    $delivery->refresh();

    expect($delivery->open_count)->toBe(2)
        ->and($delivery->opened_at->equalTo($openedAt))->toBeTrue();
});

test('a tampered or unsigned link still shows the image but records nothing', function () {
    $delivery = CampaignDelivery::factory()->create();
    $other = CampaignDelivery::factory()->create();

    $tamperedUrl = str_replace(
        '/t/open/'.$delivery->campaign_recipient_id.'/',
        '/t/open/'.$other->campaign_recipient_id.'/',
        openTrackingUrl($delivery),
    );

    $this->get($tamperedUrl)->assertOk()->assertHeader('Content-Type', 'image/gif');
    $this->get(route('campaigns.track.open', ['recipient' => $delivery->campaign_recipient_id, 'email' => $delivery->campaign_email_id]))->assertOk();

    expect($delivery->fresh()->open_count)->toBe(0)
        ->and($other->fresh()->opened_at)->toBeNull();
});

test('a failed delivery is not counted as opened', function () {
    $delivery = CampaignDelivery::factory()->failed()->create();

    $this->get(openTrackingUrl($delivery))->assertOk();

    expect($delivery->fresh()->opened_at)->toBeNull();
});

test('a campaign that does not track opens sends emails without the tracking image and records nothing', function () {
    $recipient = CampaignRecipient::factory()->create();
    $recipient->campaign->update(['tracks_opens' => false]);
    $email = CampaignEmail::factory()->for($recipient->campaign)->create();

    (new CampaignMail($email, $recipient))->assertDontSeeInHtml('/t/open/', false);

    $delivery = CampaignDelivery::factory()->create(['campaign_id' => $recipient->campaign_id, 'campaign_recipient_id' => $recipient->id, 'campaign_email_id' => $email->id]);
    $this->get(openTrackingUrl($delivery))->assertOk()->assertHeader('Content-Type', 'image/gif');

    expect($delivery->fresh()->open_count)->toBe(0)->and($delivery->fresh()->opened_at)->toBeNull();
});

test('the system setting switches the tracking off for every campaign', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create();
    $delivery = CampaignDelivery::factory()->create(['campaign_id' => $recipient->campaign_id, 'campaign_recipient_id' => $recipient->id, 'campaign_email_id' => $email->id]);

    expect(Setting::tracksOpens())->toBeTrue();
    Setting::setValue(SettingField::TrackingOpens->value, 'disabled');

    expect(Setting::tracksOpens())->toBeFalse()->and($recipient->campaign->tracksOpensNow())->toBeFalse();
    (new CampaignMail($email, $recipient))->assertDontSeeInHtml('/t/open/', false);

    $this->get(openTrackingUrl($delivery))->assertOk();
    expect($delivery->fresh()->open_count)->toBe(0);

    Setting::setValue(SettingField::TrackingOpens->value, 'enabled');
    $this->get(openTrackingUrl($delivery))->assertOk();
    expect($delivery->fresh()->open_count)->toBe(1);
});

test('duplicating a campaign copies whether it tracks opens', function () {
    $campaign = CampaignRecipient::factory()->create()->campaign;
    $campaign->update(['tracks_opens' => false]);

    expect($campaign->duplicate()->tracks_opens)->toBeFalse();
});

test('the campaign form and the stats page show the tracking state', function () {
    $this->actingAs(superAdmin());
    $campaign = CampaignRecipient::factory()->create()->campaign;
    $campaign->update(['status' => CampaignStatus::Active]);

    Livewire::test('pages::campaigns.form-page', ['campaign' => $campaign])
        ->assertSet('tracksOpens', true)
        ->set('tracksOpens', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($campaign->refresh()->tracks_opens)->toBeFalse();

    Livewire::test('pages::campaigns.stats-page', ['campaign' => $campaign])->assertSeeHtml('data-test="open-tracking-off"');

    $campaign->update(['tracks_opens' => true]);
    Livewire::test('pages::campaigns.stats-page', ['campaign' => $campaign])->assertDontSeeHtml('data-test="open-tracking-off"');

    Setting::setValue(SettingField::TrackingOpens->value, 'disabled');
    Livewire::test('pages::campaigns.form-page', ['campaign' => $campaign])->assertSeeHtml('data-test="tracking-off-globally"');
});
