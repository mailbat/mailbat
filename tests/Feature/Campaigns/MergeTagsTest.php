<?php

use App\Enums\CampaignType;
use App\Enums\Permission;
use App\Mail\CampaignMail;
use App\Mail\EmailContent;
use App\Mail\MergeTags;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\EmailLayout;
use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

function mergeTagsOf(array $attributes = []): MergeTags
{
    return MergeTags::forSubscriber(Subscriber::factory()->make([
        'first_name' => 'Anna',
        'last_name' => 'Kovács',
        'email' => 'anna+news@example.com',
        ...$attributes,
    ]));
}

test('the tags are replaced with the subscriber data, the missing ones with their fallback', function () {
    $mergeTags = mergeTagsOf(['attributes' => ['city' => 'Szeged', 'plan' => '', 'tags' => ['vip', 'early']]]);

    expect($mergeTags->inText('Szia {{ first_name }}! {{name}} ({{ email }}), {{ city }}, {{ tags }}'))
        ->toBe('Szia Anna! Kovács Anna (anna+news@example.com), Szeged, vip, early')
        ->and($mergeTags->inText('{{ plan|Alap }} – {{ unknown|nincs }} – [{{ unknown }}]'))
        ->toBe('Alap – nincs – []');
});

test('a subscriber without a name gets the fallback', function () {
    expect(mergeTagsOf(['first_name' => null])->inText('Kedves {{ first_name | olvasó }}!'))->toBe('Kedves olvasó!');
});

test('in HTML the values are escaped, and URL-encoded inside link addresses', function () {
    $mergeTags = mergeTagsOf(['first_name' => '<b>Anna</b> & {{ email }}', 'attributes' => ['website' => 'https://anna.example/?a=1&b=2']]);

    $html = $mergeTags->inHtml(
        '<p>Szia {{ first_name }}!</p>'
        .'<a href="https://example.com/?email={{ email }}">Profil</a>'
        .'<a href="https://example.com/?email=%7B%7Bemail%7D%7D">Markdown link</a>'
        .'<a href="{{ website }}">Weboldal</a>'
        .'<p>{{ city|Bud &amp; Pest }}</p>'
    );

    expect($html)
        ->toContain('<p>Szia &lt;b&gt;Anna&lt;/b&gt; &amp; &#123;&#123; email &#125;&#125;!</p>')
        ->toContain('href="https://example.com/?email=anna%2Bnews%40example.com">Profil')
        ->toContain('href="https://example.com/?email=anna%2Bnews%40example.com">Markdown link')
        ->toContain('href="https://anna.example/?a=1&amp;b=2">Weboldal')
        ->toContain('<p>Bud &amp; Pest</p>');
});

test('the sample data shows the attributes without a fallback by their key', function () {
    expect(MergeTags::sample()->inText('{{ first_name }}, {{ city }}, {{ plan|Alap }}'))->toBe('Anna, [city], Alap');
});

test('a sent email carries the recipient data in its subject, HTML part, links and text part', function () {
    $subscriber = Subscriber::factory()->create(['first_name' => 'Anna', 'email' => 'anna@example.com', 'attributes' => ['city' => 'Szeged']]);
    $recipient = CampaignRecipient::factory()->create(['subscriber_id' => $subscriber->id]);
    $email = CampaignEmail::factory()->for($recipient->campaign)->create([
        'format' => 'markdown',
        'subject' => 'Szia {{ first_name }}!',
        'body' => "Hello **{{ first_name }}** from {{ city|nowhere }}.\n\n[Your profile](https://example.com/profile?email={{email}})",
    ]);
    $mail = new CampaignMail($email, $recipient);
    $trackedProfile = URL::signedRoute('campaigns.track.click', ['recipient' => $recipient->id, 'email' => $email->id, 'url' => 'https://example.com/profile?email=anna%40example.com']);

    expect($mail->envelope()->subject)->toBe('Szia Anna!');
    $mail->assertSeeInHtml('>Anna</strong> from Szeged.', false)
        ->assertSeeInHtml('href="'.e($trackedProfile).'"', false)
        ->assertDontSeeInHtml('{{', false)
        ->assertSeeInText('Hello **Anna** from Szeged.')
        ->assertSeeInText('https://example.com/profile?email=anna@example.com');
});

test('an email of blocks is personalised too', function () {
    $subscriber = Subscriber::factory()->create(['first_name' => 'Anna']);
    $recipient = CampaignRecipient::factory()->create(['subscriber_id' => $subscriber->id]);
    $email = CampaignEmail::factory()->for($recipient->campaign)->blocks([
        ['id' => 'a', 'type' => 'heading', 'text' => 'Szia {{ first_name }}!', 'level' => 1, 'align' => 'left'],
        ['id' => 'b', 'type' => 'button', 'label' => 'Gyere, {{ first_name }}', 'url' => 'https://example.com/?n={{ first_name }}', 'align' => 'left'],
    ])->create();

    (new CampaignMail($email, $recipient))
        ->assertSeeInHtml('Szia Anna!</h1>', false)
        ->assertSeeInHtml('Gyere, Anna</a>', false)
        ->assertSeeInText('Szia Anna!');
});

describe('the editor', function () {
    beforeEach(function () {
        $this->mailingList = MailingList::factory()->create();
        $this->campaign = Campaign::factory()->create();
        $this->campaign->mailingLists()->attach($this->mailingList);
        $this->anna = Subscriber::factory()->create(['first_name' => 'Anna', 'last_name' => 'Kovács', 'attributes' => ['city' => 'Szeged']]);
        $this->mailingList->subscribers()->attach($this->anna);
        $this->email = CampaignEmail::factory()->for($this->campaign)->create(['format' => 'markdown', 'subject' => 'Szia {{ first_name }}!', 'body' => 'Üdv {{ city }}-ből, {{ citty }}!']);
    });

    test('the preview shows sample data or the data of a picked subscriber of the lists', function () {
        $this->actingAs(superAdmin());
        $outsider = Subscriber::factory()->create(['first_name' => 'Outsider']);

        Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $this->campaign, 'email' => $this->email])
            ->assertSeeHtml('Szia Anna!')
            ->assertSeeHtml('Üdv [city]-ből')
            ->assertSee('Kovács Anna – '.$this->anna->email)
            ->set('previewSubscriberId', $this->anna->id)
            ->assertSeeHtml('Üdv Szeged-ből')
            // Only the subscribers of the lists can be picked.
            ->set('previewSubscriberId', $outsider->id)
            ->assertSeeHtml('Üdv [city]-ből')
            ->assertDontSee('Outsider');
    });

    test('the tags of the lists are offered, and the unknown ones are warned about', function () {
        $this->actingAs(superAdmin());

        Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $this->campaign, 'email' => $this->email])
            ->assertSet('attributeKeys', ['city'])
            ->assertSee('{{ city }}')
            ->assertSee(__('campaigns.merge_tags.unknown', ['tags' => '{{ citty }}']));
    });

    test('the subscribers are not offered for the preview without the permission to see them', function () {
        $this->actingAs(userWithPermissions(Permission::CampaignsView, Permission::CampaignsUpdate));

        Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $this->campaign, 'email' => $this->email])
            ->assertDontSeeHtml('data-test="preview-subscriber"')
            ->set('previewSubscriberId', $this->anna->id)
            ->assertSeeHtml('Üdv [city]-ből');
    });

    test('a test email carries the data of the preview subscriber', function () {
        Mail::fake();
        $this->actingAs(superAdmin());

        Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $this->campaign, 'email' => $this->email])
            ->set('previewSubscriberId', $this->anna->id)
            ->call('sendTestMail')
            ->assertHasNoErrors();

        Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail): bool => $mail->envelope()->subject === __('campaigns.test_mail.subject_prefix').' Szia Anna!'
            && str_contains($mail->render(), 'Üdv Szeged-ből'));
    });
});

test('the link tags give the links of the recipient, and the automatic links are left out', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create([
        'format' => 'markdown',
        'body' => '[Leave]({{ unsubscribe_url }}) · [Settings]({{ preferences_url }}) · [Browser]({{ webversion_url }})',
    ]);
    $subscriber = $recipient->subscriber;
    $webViewUrl = URL::signedRoute('campaigns.web-view', ['recipient' => $recipient->id, 'email' => $email->id]);
    $mail = new CampaignMail($email, $recipient);

    $html = $mail->render();

    expect($html)
        ->toContain('href="'.e($subscriber->unsubscribeUrl($email)).'"')
        ->toContain('href="'.e($subscriber->preferencesUrl()).'"')
        ->toContain('href="'.e($webViewUrl).'"')
        ->not->toContain(__('subscriptions.unsubscribe.mail.link'))
        ->not->toContain(__('subscriptions.preferences.mail.link'))
        ->not->toContain(__('campaigns.web_view.link'));
    $mail->assertDontSeeInText(__('subscriptions.unsubscribe.mail.link'))
        ->assertSeeInText($subscriber->unsubscribeUrl($email));
    expect($mail->headers()->text['List-Unsubscribe'])->toBe('<'.$subscriber->unsubscribeUrl($email).'>');
});

test('only the automatic link of the tag used is left out', function () {
    $recipient = CampaignRecipient::factory()->create();
    $email = CampaignEmail::factory()->for($recipient->campaign)->create(['format' => 'html', 'body' => '<p><a href="{{ preferences_url }}">Settings</a></p>']);

    $html = (new CampaignMail($email, $recipient))->render();

    expect($html)
        ->toContain(__('subscriptions.unsubscribe.mail.link'))
        ->toContain(__('campaigns.web_view.link'))
        ->not->toContain(__('subscriptions.preferences.mail.link'));
});

test('a link tag in the layout counts too', function () {
    $recipient = CampaignRecipient::factory()->create();
    $layout = EmailLayout::factory()->create(['html' => '<html><body>{{ content }}<a href="{{ unsubscribe_url }}">Leave</a></body></html>']);
    $email = CampaignEmail::factory()->for($recipient->campaign)->create(['format' => 'markdown', 'body' => 'Hello', 'email_layout_id' => $layout->id]);

    $html = (new CampaignMail($email, $recipient))->render();

    expect($html)
        ->toContain('href="'.e($recipient->subscriber->unsubscribeUrl($email)).'"')
        ->not->toContain(__('subscriptions.unsubscribe.mail.link'));
});

test('the link tags lead nowhere in a preview and show their fallback in the archive', function () {
    $campaign = Campaign::factory()->create(['type' => CampaignType::Broadcast, 'in_public_archive' => true]);
    $email = CampaignEmail::factory()->for($campaign)->create([
        'format' => 'html',
        'body' => '<p><a href="{{ unsubscribe_url }}">Leave</a> {{ webversion_url|no link here }}</p>',
        'dispatched_at' => now(),
    ]);

    expect(CampaignMail::preview($email)->render())->toMatch('~<a href="#"[^>]*>Leave</a> #~')
        ->and(CampaignMail::forArchive($email)->render())->toMatch('~<a href=""[^>]*>Leave</a> no link here~');
});

test('a Markdown link whose address has a tag with spaces is still a link', function () {
    $html = (new EmailContent(
        CampaignEmail::factory()->make(['format' => 'markdown', 'body' => '[Shop](https://example.com/?e={{ email }}&n={{ first_name | dear reader }})']),
        mergeTagsOf(['first_name' => null]),
    ))->html();

    expect($html)->toContain('<a href="https://example.com/?e=anna%2Bnews%40example.com&amp;n=dear%20reader">Shop</a>');
});
