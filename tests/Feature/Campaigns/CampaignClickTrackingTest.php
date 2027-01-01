<?php

use App\Mail\CampaignMail;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use Illuminate\Support\Facades\URL;

function clickTrackingUrl(CampaignDelivery $delivery, string $url): string
{
    return URL::signedRoute('campaigns.track.click', [
        'recipient' => $delivery->campaign_recipient_id,
        'email' => $delivery->campaign_email_id,
        'url' => $url,
    ]);
}

test('the web links of the email lead through the click tracking, the others and the unsubscribe link do not', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create([
        'body' => "[Shop](https://example.com/shop?a=1&b=2)\n\n<a href=\"https://example.com/blog\">Blog</a>\n\n<a href=\"mailto:info@example.com\">Mail</a>",
    ]);
    $mail = new CampaignMail($email, $recipient);
    $tracked = fn (string $url): string => e(URL::signedRoute('campaigns.track.click', ['recipient' => $recipient->id, 'email' => $email->id, 'url' => $url]));

    $mail->assertSeeInHtml('href="'.$tracked('https://example.com/shop?a=1&b=2').'"', false)
        ->assertSeeInHtml('href="'.$tracked('https://example.com/blog').'"', false)
        ->assertSeeInHtml('href="mailto:info@example.com"', false)
        ->assertSeeInHtml('href="'.e($recipient->subscriber->unsubscribeUrl($email)).'"', false)
        ->assertDontSeeInHtml('href="https://example.com/blog"', false);
});

test('a click is recorded and the reader is sent on to the address', function () {
    $this->freezeSecond();
    $delivery = CampaignDelivery::factory()->create();

    $this->get(clickTrackingUrl($delivery, 'https://example.com/shop'))->assertRedirect('https://example.com/shop');
    $this->travel(1)->hour();
    $this->get(clickTrackingUrl($delivery, 'https://example.com/blog'))->assertRedirect('https://example.com/blog');

    $delivery->refresh();

    expect($delivery->click_count)->toBe(2)
        ->and($delivery->clicked_at->equalTo(now()->subHour()))->toBeTrue()
        ->and($delivery->clicks()->pluck('url')->all())->toBe(['https://example.com/shop', 'https://example.com/blog'])
        // A click means the email was opened, even if its image was blocked.
        ->and($delivery->wasOpened())->toBeTrue();
});

test('the link cannot be turned into a redirect to another address', function () {
    $delivery = CampaignDelivery::factory()->create();

    $tamperedUrl = str_replace(urlencode('https://example.com/shop'), urlencode('https://evil.example'), clickTrackingUrl($delivery, 'https://example.com/shop'));

    $this->get($tamperedUrl)->assertForbidden();
    $this->get(route('campaigns.track.click', ['recipient' => $delivery->campaign_recipient_id, 'email' => $delivery->campaign_email_id, 'url' => 'https://evil.example']))->assertForbidden();

    expect($delivery->fresh()->click_count)->toBe(0);
});

test('a link of a deleted email still leads to its address', function () {
    $delivery = CampaignDelivery::factory()->create();
    $url = clickTrackingUrl($delivery, 'https://example.com/shop');

    $delivery->email->delete();

    $this->get($url)->assertRedirect('https://example.com/shop');
});
