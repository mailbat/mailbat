<?php

use App\Mail\CampaignMail;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use Illuminate\Support\Facades\URL;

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
