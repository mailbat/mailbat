<?php

use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Mail\CampaignMail;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\EmailLayout;
use App\Models\EmailTemplate;
use App\Models\Subscriber;
use Livewire\Livewire;

test('the layout pages need the view permission, and creating one the update permission', function () {
    $layout = EmailLayout::factory()->create();

    $this->get(route('email-layouts.index'))->assertRedirect(route('login'));

    $this->actingAs(userWithPermissions());
    $this->get(route('email-layouts.index'))->assertForbidden();
    $this->get(route('email-layouts.edit', $layout))->assertForbidden();

    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $this->get(route('email-layouts.index'))->assertOk()->assertSee($layout->name);
    $this->get(route('email-layouts.edit', $layout))->assertOk()->assertSee(__('content.read_only'));
    $this->get(route('email-layouts.create'))->assertForbidden();

    Livewire::test('pages::email-layouts.form-page', ['emailLayout' => $layout])
        ->set('name', 'Changed')
        ->call('save')
        ->assertForbidden();

    expect($layout->fresh()->name)->not->toBe('Changed');
});

test('a new layout starts from the starter HTML, and the first one becomes the default', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::email-layouts.form-page')
        ->assertSet('html', EmailLayout::starterHtml())
        ->assertSet('isDefault', true)
        ->set('name', ' Brand ')
        ->call('save')
        ->assertHasNoErrors();

    $layout = EmailLayout::query()->sole();
    expect($layout)
        ->name->toBe('Brand')
        ->is_default->toBeTrue()
        ->and(EmailLayout::hasContentTag($layout->html))->toBeTrue();

    Livewire::test('pages::email-layouts.form-page')->assertSet('isDefault', false);
});

test('a layout must have the content tag', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::email-layouts.form-page')
        ->set('name', 'Broken')
        ->set('html', '<html><body>No place for the content</body></html>')
        ->call('save')
        ->assertHasErrors('html');

    expect(EmailLayout::query()->exists())->toBeFalse();
});

test('the preview shows a sample email in the layout as it is written', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::email-layouts.form-page')
        ->set('html', '<html><body><header>Brand header</header>{{ content }}</body></html>')
        ->assertSee('Brand header', false)
        ->assertSee(e(__('content.layouts.preview_note')), false);
});

test('only one layout is the default, and the built-in theme can be the default again', function () {
    $this->actingAs(superAdmin());
    $first = EmailLayout::factory()->default()->create();
    $second = EmailLayout::factory()->create();

    $page = Livewire::test('pages::email-layouts.index-page')->call('makeDefault', $second->id);

    expect($first->fresh()->is_default)->toBeFalse()
        ->and($second->fresh()->is_default)->toBeTrue()
        ->and(EmailLayout::default()?->is($second))->toBeTrue();

    $page->call('clearDefault');

    expect(EmailLayout::default())->toBeNull();
});

test('deleting a layout sends its emails and templates in the default one', function () {
    $this->actingAs(superAdmin());
    $layout = EmailLayout::factory()->create();
    $email = CampaignEmail::factory()->create(['email_layout_id' => $layout->id]);
    $template = EmailTemplate::factory()->create(['email_layout_id' => $layout->id]);

    Livewire::test('pages::email-layouts.index-page')
        ->call('confirmDelete', $layout->id)
        ->assertSee(__('content.layouts.delete_in_use', ['emails' => 1, 'templates' => 1]))
        ->call('deleteLayout');

    expect($layout->fresh())->toBeNull()
        ->and($email->fresh()->email_layout_id)->toBeNull()
        ->and($template->fresh()->email_layout_id)->toBeNull();
});

test('a sent email is put into its layout, with the merge tags replaced, the CSS inlined and the unsubscribe footer', function () {
    $layout = EmailLayout::factory()->create([
        'html' => '<html><head><style>.frame { color: #123456; }</style></head><body><div class="frame">Hi {{ first_name }}! {{ content }}</div></body></html>',
    ]);
    $email = CampaignEmail::factory()->create(['format' => EmailFormat::Markdown, 'body' => 'Read [this](https://example.com/news).', 'email_layout_id' => $layout->id]);
    $recipient = CampaignRecipient::factory()->for($email->campaign)->for(Subscriber::factory()->create(['first_name' => 'Anna']))->create();

    $html = (new CampaignMail($email, $recipient))->render();

    expect($html)
        ->toContain('Hi Anna!')
        ->toContain('style="color: #123456;"')
        ->toContain('Read <a href="')
        ->toContain('/t/click/')
        ->toContain(__('subscriptions.unsubscribe.mail.link'))
        ->not->toContain('{{ content }}');
});

test('the emails without a layout of their own get the default one, or the mail theme without a default', function () {
    $email = CampaignEmail::factory()->create(['format' => EmailFormat::Markdown, 'body' => 'Hello']);

    expect(CampaignMail::preview($email)->render())->not->toContain('Default frame');

    EmailLayout::factory()->default()->create(['html' => '<html><body>Default frame {{ content }}</body></html>']);

    expect(CampaignMail::preview($email->fresh())->render())->toContain('Default frame');
});

test('a plain text email and a whole HTML document get no layout', function (EmailFormat $format, string $body) {
    EmailLayout::factory()->default()->create(['html' => '<html><body>Default frame {{ content }}</body></html>']);
    $email = CampaignEmail::factory()->create(['format' => $format, 'body' => $body]);

    expect($email->layoutToSendIn())->toBeNull()
        ->and(CampaignMail::preview($email)->render())->not->toContain('Default frame');
})->with([
    'plain text' => [EmailFormat::Text, 'Hello'],
    'HTML document' => [EmailFormat::Html, '<html><body><p>Hello</p></body></html>'],
]);
