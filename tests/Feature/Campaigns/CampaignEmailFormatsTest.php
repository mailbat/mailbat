<?php

use App\Enums\SettingField;
use App\Mail\CampaignMail;
use App\Mail\SenderDetails;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\Setting;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

function campaignMailFor(array $attributes, ?CampaignEmail $email = null): CampaignMail
{
    $recipient = CampaignRecipient::factory()->create();
    $email ??= CampaignEmail::factory()->for($recipient->campaign)->create($attributes);

    return new CampaignMail($email, $recipient);
}

test('a markdown email is rendered into the mail theme, with a plain text part', function () {
    $mail = campaignMailFor(['format' => 'markdown', 'body' => "# Hello\n\nSome **bold** text."]);

    $mail->assertSeeInHtml('Hello</h1>', false)
        ->assertSeeInHtml('<strong', false)
        ->assertSeeInText('Some **bold** text.')
        ->assertSeeInText(__('subscriptions.unsubscribe.mail.link'));
});

test('an email of blocks renders its headings, texts, buttons and images, with tracked links', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->blocks([
        ['id' => 'a', 'type' => 'heading', 'text' => 'Big news', 'level' => 2, 'align' => 'center'],
        ['id' => 'b', 'type' => 'text', 'text' => "First line\n\nSecond paragraph", 'align' => 'left'],
        ['id' => 'c', 'type' => 'button', 'label' => 'Shop now', 'url' => 'https://example.com/shop', 'align' => 'center'],
        ['id' => 'd', 'type' => 'image', 'src' => 'https://example.com/banner.png', 'alt' => 'Banner', 'url' => '', 'align' => 'center'],
        ['id' => 'e', 'type' => 'divider'],
        ['id' => 'f', 'type' => 'spacer', 'height' => 32],
    ])->create();
    $mail = new CampaignMail($email, $recipient);
    $trackedShop = URL::signedRoute('campaigns.track.click', ['recipient' => $recipient->id, 'email' => $email->id, 'url' => 'https://example.com/shop']);

    $mail->assertSeeInHtml('Big news</h2>', false)
        ->assertSeeInHtml('Second paragraph</p>', false)
        ->assertSeeInHtml('href="'.e($trackedShop).'"', false)
        ->assertSeeInHtml('Shop now</a>', false)
        ->assertSeeInHtml('src="https://example.com/banner.png"', false)
        ->assertSeeInHtml('height: 32px', false)
        ->assertSeeInText('Big news')
        ->assertSeeInText('Shop now (https://example.com/shop)');
});

test('a whole HTML document is sent as it is, with the unsubscribe footer and the tracking image before its end', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create([
        'format' => 'html',
        'body' => '<!DOCTYPE html><html><body style="background: #123456;"><p>Custom <a href="https://example.com">design</a></p></body></html>',
    ]);
    $html = (new CampaignMail($email, $recipient))->render();

    expect($html)->toStartWith('<!DOCTYPE html><html><body style="background: #123456;">')
        ->toContain(e($recipient->subscriber->unsubscribeUrl($email)))
        ->toContain(e(URL::signedRoute('campaigns.track.open', ['recipient' => $recipient->id, 'email' => $email->id])))
        ->toContain(e(URL::signedRoute('campaigns.track.click', ['recipient' => $recipient->id, 'email' => $email->id, 'url' => 'https://example.com'])))
        ->toEndWith('</body></html>')
        ->not->toContain('© '.date('Y'));
});

test('an HTML fragment goes into the mail theme, even with empty lines in it', function () {
    $mail = campaignMailFor(['format' => 'html', 'body' => "<table>\n\n    <tr><td>Cell</td></tr>\n\n</table>\n\n<p>After</p>"]);

    $mail->assertSeeInHtml('Cell</td>', false)
        ->assertSeeInHtml('After</p>', false)
        ->assertDontSeeInHtml('<pre', false)
        ->assertDontSeeInHtml('&lt;tr&gt;', false);
});

test('a plain text email has no HTML part, so nothing in it is tracked', function () {
    $mail = campaignMailFor(['format' => 'text', 'body' => "Hi!\n\nVisit https://example.com"]);
    $mail->render();

    $mail->assertSeeInText('Visit https://example.com')
        ->assertSeeInText(__('subscriptions.unsubscribe.mail.link'));

    expect($mail->content()->text)->toBe('mail.campaign-text')
        ->and($mail->content()->markdown)->toBeNull()
        ->and($mail->content()->htmlString)->toBeNull();
});

test('a preview tracks nothing', function () {
    $email = CampaignEmail::factory()->create(['body' => '[Shop](https://example.com/shop)']);
    $html = CampaignMail::preview($email)->render();

    expect($html)->toContain('href="https://example.com/shop"')
        ->not->toContain('/t/open/')
        ->not->toContain('/t/click/');
});

test('the sender company details of the settings are shown in the footer of every format', function (array $attributes) {
    Setting::setValue(SettingField::FooterCompanyName->value, 'Példa Kft.');
    Setting::setValue(SettingField::FooterAddress->value, "1051 Budapest\nMinta utca 1.");
    Setting::setValue(SettingField::FooterDetails->value, 'Adószám: 12345678-1-41');

    campaignMailFor($attributes)
        ->assertSeeInHtml('Példa Kft.')
        ->assertSeeInHtml('Minta utca 1.')
        ->assertSeeInText('Példa Kft.')
        ->assertSeeInText('Adószám: 12345678-1-41');
})->with([
    'markdown' => [['format' => 'markdown', 'body' => 'Hello']],
    'whole html document' => [['format' => 'html', 'body' => '<html><body><p>Hello</p></body></html>']],
]);

test('a plain text email carries the sender company details too', function () {
    Setting::setValue(SettingField::FooterAddress->value, '1051 Budapest, Minta utca 1.');

    campaignMailFor(['format' => 'text', 'body' => 'Hello'])->assertSeeInText('1051 Budapest, Minta utca 1.');
});

test('the footer has no company details until they are set', function () {
    expect(SenderDetails::lines())->toBe([]);

    campaignMailFor(['format' => 'markdown', 'body' => 'Hello'])->assertDontSeeInText('Kft.');
});

test('the footer settings are saved from the system settings page', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page')
        ->call('selectGroup', 'footer')
        ->set('values.footer.company_name', ' Példa Kft. ')
        ->set('values.footer.address', "1051 Budapest\nMinta utca 1.")
        ->set('values.footer.details', str_repeat('a', 501))
        ->call('save')
        ->assertHasErrors('values.footer.details')
        ->set('values.footer.details', 'Adószám: 12345678-1-41')
        ->call('save')
        ->assertHasNoErrors();

    expect(SenderDetails::lines())->toBe(['Példa Kft.', '1051 Budapest', 'Minta utca 1.', 'Adószám: 12345678-1-41']);
});
