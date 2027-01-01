<?php

use App\Models\Campaign;
use App\Models\CampaignClick;
use App\Models\CampaignDelivery;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

function utmClickUrl(CampaignDelivery $delivery, string $url): string
{
    return URL::signedRoute('campaigns.track.click', ['recipient' => $delivery->campaign_recipient_id, 'email' => $delivery->campaign_email_id, 'url' => $url]);
}

test('the links get the utm parameters set on the campaign, or the defaults', function (array $campaignAttributes, string $expected) {
    $campaign = Campaign::factory()->create(['name' => 'Spring Sale 2027', 'adds_utm_parameters' => true, ...$campaignAttributes]);

    expect($campaign->withUtmParameters('https://example.com/shop'))->toBe($expected);
})->with([
    'the defaults' => [[], 'https://example.com/shop?utm_source=newsletter&utm_medium=email&utm_campaign=spring-sale-2027'],
    'set on the campaign' => [
        ['utm_source' => 'mailbat', 'utm_medium' => 'e-mail', 'utm_campaign' => 'tavasz 2027'],
        'https://example.com/shop?utm_source=mailbat&utm_medium=e-mail&utm_campaign=tavasz%202027',
    ],
]);

test('the other parameters, the fragment and a utm parameter the link has are kept', function (string $url, string $expected) {
    $campaign = Campaign::factory()->create(['name' => 'Sale', 'adds_utm_parameters' => true]);

    expect($campaign->withUtmParameters($url))->toBe($expected);
})->with([
    'other parameters and a fragment' => ['https://example.com/shop?color=red#sizes', 'https://example.com/shop?color=red&utm_source=newsletter&utm_medium=email&utm_campaign=sale#sizes'],
    'a utm parameter of its own' => ['https://example.com/?utm_source=partner', 'https://example.com/?utm_source=partner&utm_medium=email&utm_campaign=sale'],
    'every utm parameter of its own' => ['https://example.com/?utm_source=a&utm_medium=b&utm_campaign=c', 'https://example.com/?utm_source=a&utm_medium=b&utm_campaign=c'],
]);

test('a campaign without utm parameters leaves the links as they are', function () {
    $campaign = Campaign::factory()->create(['utm_source' => 'mailbat']);

    expect($campaign->withUtmParameters('https://example.com/shop'))->toBe('https://example.com/shop');
});

test('the reader is sent on with the utm parameters, and the click is kept with the link as written', function () {
    $delivery = CampaignDelivery::factory()->create();
    $delivery->campaign->update(['name' => 'Sale', 'adds_utm_parameters' => true]);

    $this->get(utmClickUrl($delivery, 'https://example.com/shop'), ['User-Agent' => 'Mozilla/5.0 (Macintosh) Safari/605.1.15'])
        ->assertRedirect('https://example.com/shop?utm_source=newsletter&utm_medium=email&utm_campaign=sale');

    expect(CampaignClick::sole()->url)->toBe('https://example.com/shop');
});

test('the utm parameters are set in the campaign form', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create();

    Livewire::test('pages::campaigns.form-page', ['campaign' => $campaign])
        ->set('addsUtmParameters', true)
        ->set('utmSource', ' mailbat ')
        ->set('utmCampaign', str_repeat('a', 101))
        ->call('save')
        ->assertHasErrors(['utmCampaign' => 'max'])
        ->set('utmCampaign', '')
        ->call('save')
        ->assertHasNoErrors();

    expect($campaign->fresh())
        ->adds_utm_parameters->toBeTrue()
        ->utm_source->toBe('mailbat')
        ->utm_medium->toBeNull()
        ->utm_campaign->toBeNull();
});

test('a copy of the campaign keeps its utm parameters', function () {
    $campaign = Campaign::factory()->create(['adds_utm_parameters' => true, 'utm_source' => 'mailbat']);

    expect($campaign->duplicate())->adds_utm_parameters->toBeTrue()->utm_source->toBe('mailbat');
});
