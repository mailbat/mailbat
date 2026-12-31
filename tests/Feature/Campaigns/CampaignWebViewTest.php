<?php

use App\Mail\CampaignMail;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use Illuminate\Support\Facades\URL;

function webViewUrl(CampaignRecipient $recipient, CampaignEmail $email): string
{
    return URL::signedRoute('campaigns.web-view', ['recipient' => $recipient->id, 'email' => $email->id]);
}

test('the email starts with an untracked link that opens it in a browser, in its HTML and its text part', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create(['format' => 'markdown', 'body' => 'Hello']);
    $mail = new CampaignMail($email, $recipient);

    $mail->assertSeeInOrderInHtml(['href="'.e(webViewUrl($recipient, $email)).'"', __('campaigns.web_view.link'), 'Hello'], false)
        ->assertSeeInOrderInText([webViewUrl($recipient, $email), 'Hello']);
});

test('a whole HTML document gets the link at the top of its body', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create([
        'format' => 'html',
        'body' => '<!DOCTYPE html><html><head><title>News</title></head><body style="background: #123456;"><p>Custom</p></body></html>',
    ]);

    $html = (new CampaignMail($email, $recipient))->render();

    expect($html)->toMatch('~<body style="background: #123456;">\s*<div[^>]*>\s*<a href="'.preg_quote(e(webViewUrl($recipient, $email)), '~').'"~');
});

test('a preview links to nowhere', function () {
    $email = CampaignEmail::factory()->create(['format' => 'markdown']);

    CampaignMail::preview($email)->assertSeeInHtml('href="#"', false)->assertSeeInHtml(__('campaigns.web_view.link'));
});

test('the link shows the email of the recipient in the browser, tracked, without the link itself', function () {
    $recipient = CampaignRecipient::factory()->create();
    $recipient->subscriber->update(['first_name' => 'Anna']);
    $email = CampaignEmail::factory()->for($recipient->campaign)->create([
        'format' => 'markdown',
        'body' => "Hello {{ first_name }}!\n\n[Shop](https://example.com/shop)",
    ]);
    $trackedShop = URL::signedRoute('campaigns.track.click', ['recipient' => $recipient->id, 'email' => $email->id, 'url' => 'https://example.com/shop']);

    $this->get(webViewUrl($recipient, $email))
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSee('Hello Anna!')
        ->assertSee('href="'.e($trackedShop).'"', false)
        ->assertSee(route('campaigns.track.open', ['recipient' => $recipient->id, 'email' => $email->id]))
        ->assertDontSee(__('campaigns.web_view.link'));
});

test('the email in the browser runs no scripts and may not be framed, but loads images from anywhere', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create(['format' => 'markdown']);

    $response = $this->get(webViewUrl($recipient, $email));

    $response->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'no-referrer');
    expect($response->headers->get('Content-Security-Policy'))
        ->toContain("default-src 'none'")
        ->toContain('img-src * data:')
        ->toContain("form-action 'none'")
        ->toContain("frame-ancestors 'none'")
        ->not->toContain('script-src');
});

test('a plain text email is shown preformatted in the browser', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create(['format' => 'text', 'body' => 'Plain <b>news</b>']);

    $this->get(webViewUrl($recipient, $email))
        ->assertOk()
        ->assertSee('<pre', false)
        ->assertSee('Plain &lt;b&gt;news&lt;/b&gt;', false)
        ->assertDontSee(__('campaigns.web_view.text'));
});

test('an unsigned or tampered link is forbidden', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create();
    $otherRecipient = CampaignRecipient::factory()->for($recipient->campaign)->create();

    $this->get(route('campaigns.web-view', ['recipient' => $recipient->id, 'email' => $email->id]))->assertForbidden();
    $this->get(str_replace('/v/'.$recipient->id.'/', '/v/'.$otherRecipient->id.'/', webViewUrl($recipient, $email)))->assertForbidden();
});

test('an email of another campaign or a deleted email is not found', function () {
    $recipient = CampaignRecipient::factory()->create();
    $otherCampaignEmail = CampaignEmail::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create();
    $url = webViewUrl($recipient, $email);

    $this->get(webViewUrl($recipient, $otherCampaignEmail))->assertNotFound();

    $email->delete();

    $this->get($url)->assertNotFound();
});
