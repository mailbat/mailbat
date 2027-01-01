<?php

use App\Enums\MachineTrafficReason;
use App\Enums\SettingField;
use App\Models\CampaignClick;
use App\Models\CampaignDelivery;
use App\Models\Setting;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

const BROWSER_USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15';

beforeEach(function () {
    $this->freezeSecond();
});

function machineClickUrl(CampaignDelivery $delivery, string $url): string
{
    return URL::signedRoute('campaigns.track.click', ['recipient' => $delivery->campaign_recipient_id, 'email' => $delivery->campaign_email_id, 'url' => $url]);
}

function machineOpenUrl(CampaignDelivery $delivery): string
{
    return URL::signedRoute('campaigns.track.open', ['recipient' => $delivery->campaign_recipient_id, 'email' => $delivery->campaign_email_id]);
}

test('a click of a machine is kept with its reason, redirected, but does not count', function (array $request, MachineTrafficReason $reason) {
    $delivery = CampaignDelivery::factory()->create(['sent_at' => now()->subSeconds($request['sent_seconds_ago'] ?? 300)]);

    $this->call($request['method'] ?? 'GET', machineClickUrl($delivery, 'https://example.com/shop'), server: ['HTTP_USER_AGENT' => $request['user_agent'] ?? BROWSER_USER_AGENT])
        ->assertRedirect('https://example.com/shop');

    expect(CampaignClick::sole()->machine_reason)->toBe($reason)
        ->and($delivery->fresh())->click_count->toBe(0)->clicked_at->toBeNull()->opened_at->toBeNull();
})->with([
    'a link scanner' => [['user_agent' => 'Mozilla/5.0 (compatible; Barracuda Sentinel)'], MachineTrafficReason::UserAgent],
    'a script' => [['user_agent' => 'python-requests/2.31'], MachineTrafficReason::UserAgent],
    'no user agent' => [['user_agent' => ''], MachineTrafficReason::UserAgent],
    'a head request' => [['method' => 'HEAD'], MachineTrafficReason::UserAgent],
    'seconds after the sending' => [['sent_seconds_ago' => 4], MachineTrafficReason::TooFast],
]);

test('a person\'s click counts, and their click on several links over time too', function () {
    $delivery = CampaignDelivery::factory()->create();

    $this->get(machineClickUrl($delivery, 'https://example.com/shop'), ['User-Agent' => BROWSER_USER_AGENT]);
    $this->travel(1)->minute();
    $this->get(machineClickUrl($delivery, 'https://example.com/blog'), ['User-Agent' => BROWSER_USER_AGENT]);

    expect($delivery->fresh())->click_count->toBe(2)->opened_at->not->toBeNull()
        ->and(CampaignClick::query()->whereNotNull('machine_reason')->count())->toBe(0);
});

test('several links clicked within seconds are a scanner\'s, the first one taken back too', function () {
    $delivery = CampaignDelivery::factory()->create();

    $this->get(machineClickUrl($delivery, 'https://example.com/shop'), ['User-Agent' => BROWSER_USER_AGENT]);
    expect($delivery->fresh()->click_count)->toBe(1);

    $this->travel(1)->second();
    $this->get(machineClickUrl($delivery, 'https://example.com/blog'), ['User-Agent' => BROWSER_USER_AGENT]);

    expect($delivery->fresh())->click_count->toBe(0)->clicked_at->toBeNull()
        ->and(CampaignClick::query()->pluck('machine_reason')->all())->toBe([MachineTrafficReason::Burst, MachineTrafficReason::Burst]);
});

test('the same link clicked twice quickly is still a person\'s', function () {
    $delivery = CampaignDelivery::factory()->create();

    $this->get(machineClickUrl($delivery, 'https://example.com/shop'), ['User-Agent' => BROWSER_USER_AGENT]);
    $this->get(machineClickUrl($delivery, 'https://example.com/shop'), ['User-Agent' => BROWSER_USER_AGENT]);

    expect($delivery->fresh()->click_count)->toBe(2);
});

test('an open of a machine is counted apart and does not open the email', function (string $ip, string $userAgent, int $sentSecondsAgo) {
    $delivery = CampaignDelivery::factory()->create(['sent_at' => now()->subSeconds($sentSecondsAgo)]);

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get(machineOpenUrl($delivery), ['User-Agent' => $userAgent])->assertOk();
    $this->get(machineOpenUrl($delivery), ['User-Agent' => $userAgent])->assertOk();

    expect($delivery->fresh())->open_count->toBe(0)->opened_at->toBeNull()->machine_open_count->toBe(2);
})->with([
    'apple mail privacy protection' => ['17.58.101.4', 'Mozilla/5.0', 300],
    'a scanner' => ['203.0.113.5', 'Mozilla/5.0 (compatible; Mimecast)', 300],
    'seconds after the sending' => ['203.0.113.5', BROWSER_USER_AGENT, 2],
]);

test('the gmail image proxy opens the email: it loads the image when the recipient reads it', function () {
    $delivery = CampaignDelivery::factory()->create();

    $this->get(machineOpenUrl($delivery), ['User-Agent' => 'Mozilla/5.0 (Windows NT 5.1; rv:11.0) Gecko Firefox/11.0 (via ggpht.com GoogleImageProxy)']);

    expect($delivery->fresh())->open_count->toBe(1)->machine_open_count->toBe(0);
});

test('with the filter switched off every open and click counts', function () {
    Setting::setValue(SettingField::TrackingMachineFilter->value, 'disabled');
    $delivery = CampaignDelivery::factory()->create(['sent_at' => now()]);

    $this->get(machineOpenUrl($delivery), ['User-Agent' => 'python-requests/2.31']);
    $this->get(machineClickUrl($delivery, 'https://example.com/shop'), ['User-Agent' => 'python-requests/2.31']);
    $this->get(machineClickUrl($delivery, 'https://example.com/blog'), ['User-Agent' => 'python-requests/2.31']);

    expect($delivery->fresh())->open_count->toBe(1)->click_count->toBe(2)->machine_open_count->toBe(0);
});

test('the statistics leave the machine traffic out and tell how much', function () {
    $this->actingAs(superAdmin());
    $delivery = CampaignDelivery::factory()->create(['machine_open_count' => 3]);
    $delivery->recordClick('https://example.com/shop', MachineTrafficReason::UserAgent);
    $this->travel(1)->hour();
    $delivery->recordClick('https://example.com/real');
    $delivery->campaign->update(['status' => 'active', 'started_at' => now()]);

    Livewire::test('pages::campaigns.stats-page', ['campaign' => $delivery->campaign])
        ->assertSet('topLinks', [['url' => 'https://example.com/real', 'clicks' => 1, 'recipients' => 1]])
        ->assertSee(__('campaigns.machine_traffic.left_out', ['opens' => 3, 'clicks' => 1]));
});
