<?php

use App\Enums\EmailBlockType;
use App\Enums\EmailFormat;
use App\Enums\LogoVariant;
use App\Enums\Permission;
use App\Mail\CampaignMail;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\EmailLayout;
use App\Models\Setting;
use App\Models\Subscriber;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('public', ['url' => 'https://mailbat.example/storage']);
});

/**
 * Store a fake image as the logo and give back its address.
 */
function uploadedLogo(LogoVariant $variant = LogoVariant::Light): string
{
    Setting::storeLogo($variant, UploadedFile::fake()->image("logo-{$variant->value}.png", 200, 60));

    return (string) Setting::logoUrl($variant);
}

test('the light and the dark mode logo can be uploaded on the site tab, each replacing the one before', function () {
    $this->actingAs(superAdmin());

    $page = Livewire::test('pages::system-settings.index-page')
        ->assertSeeHtml('data-test="logo-card"')
        ->set('logoUploads.light', UploadedFile::fake()->image('first.png'))
        ->assertHasNoErrors()
        ->assertSet('logoUploads', []);

    $firstPath = Setting::getValue(LogoVariant::Light->settingName());
    Storage::disk('public')->assertExists($firstPath);

    $page->set('logoUploads.light', UploadedFile::fake()->image('second.png'))
        ->set('logoUploads.dark', UploadedFile::fake()->image('dark.png'))
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="logo-light"')
        ->assertSeeHtml('data-test="logo-dark"');

    $secondPath = Setting::getValue(LogoVariant::Light->settingName());

    expect($secondPath)->not->toBe($firstPath)
        ->and(Setting::hasLogo(LogoVariant::Dark))->toBeTrue();
    Storage::disk('public')->assertMissing($firstPath);
    Storage::disk('public')->assertExists($secondPath);
});

test('a logo must be an image of at most the allowed size', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page')
        ->set('logoUploads.light', UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf'))
        ->assertHasErrors('logoUploads.light')
        ->set('logoUploads.dark', UploadedFile::fake()->image('huge.png')->size(3000))
        ->assertHasErrors('logoUploads.dark');

    expect(Setting::hasLogo(LogoVariant::Light))->toBeFalse()
        ->and(Setting::hasLogo(LogoVariant::Dark))->toBeFalse();
});

test('a logo can be removed with its file', function () {
    $this->actingAs(superAdmin());
    uploadedLogo();
    $path = Setting::getValue(LogoVariant::Light->settingName());

    Livewire::test('pages::system-settings.index-page')
        ->call('removeLogo', 'light')
        ->assertDontSeeHtml('data-test="logo-light"');

    expect(Setting::hasLogo(LogoVariant::Light))->toBeFalse();
    Storage::disk('public')->assertMissing($path);
});

test('users who may only view the settings cannot upload or remove a logo', function () {
    $this->actingAs(userWithPermissions(Permission::SettingsView));
    uploadedLogo();

    Livewire::test('pages::system-settings.index-page')
        ->assertDontSeeHtml('wire:model="logoUploads.light"')
        ->set('logoUploads.light', UploadedFile::fake()->image('other.png'))
        ->assertForbidden();

    Livewire::test('pages::system-settings.index-page')
        ->call('removeLogo', 'light')
        ->assertForbidden();

    expect(Setting::hasLogo(LogoVariant::Light))->toBeTrue();
});

test('the logo tags give the addresses of the logos in a sent email, the dark one falling back to the light one', function () {
    $logoUrl = uploadedLogo();
    $email = CampaignEmail::factory()->create([
        'format' => EmailFormat::Html,
        'body' => '<p><img src="{{ logo }}" alt="Logo"><img src="{{ logo_dark }}" alt="Dark"></p>',
    ]);
    $recipient = CampaignRecipient::factory()->for($email->campaign)->for(Subscriber::factory())->create();

    $html = (new CampaignMail($email, $recipient))->render();

    expect($html)->toContain('src="'.$logoUrl.'" alt="Logo"')
        ->toContain('src="'.$logoUrl.'" alt="Dark"');

    $darkUrl = uploadedLogo(LogoVariant::Dark);

    expect((new CampaignMail($email, $recipient))->render())->toContain('src="'.$darkUrl.'" alt="Dark"');
});

test('without an uploaded logo the logo tag is empty, or its fallback', function () {
    $email = CampaignEmail::factory()->create([
        'format' => EmailFormat::Html,
        'body' => '<p><img src="{{ logo|https://example.com/fallback.png }}" alt="Logo"> [{{ logo }}]</p>',
    ]);
    $recipient = CampaignRecipient::factory()->for($email->campaign)->for(Subscriber::factory())->create();

    expect((new CampaignMail($email, $recipient))->render())
        ->toContain('src="https://example.com/fallback.png"')
        ->toContain('[]');
});

test('an image block can show the logo by its tag', function () {
    $logoUrl = uploadedLogo();
    $email = CampaignEmail::factory()->create([
        'format' => EmailFormat::Blocks,
        'blocks' => [['id' => 'b1', 'type' => EmailBlockType::Image->value, 'src' => '', 'alt' => '', 'url' => '', 'align' => 'center', 'width' => 100]],
    ]);
    $this->actingAs(superAdmin());

    Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $email->campaign, 'email' => $email])
        ->assertSeeHtml('data-test="use-logo"')
        ->call('useLogo', 'b1')
        ->assertSet('blocks.0.src', '{{ logo }}')
        ->assertSeeHtml('src="'.$logoUrl.'"')
        ->call('save')
        ->assertHasNoErrors();

    $recipient = CampaignRecipient::factory()->for($email->campaign)->for(Subscriber::factory())->create();

    expect((new CampaignMail($email->fresh(), $recipient))->render())->toContain('src="'.$logoUrl.'"');
});

test('the address of an image block must be a web address or a logo tag', function (string $src, bool $isValid) {
    $email = CampaignEmail::factory()->create([
        'format' => EmailFormat::Blocks,
        'blocks' => [['id' => 'b1', 'type' => EmailBlockType::Image->value, 'src' => $src, 'alt' => '', 'url' => '', 'align' => 'center', 'width' => 100]],
    ]);
    $this->actingAs(superAdmin());

    $page = Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $email->campaign, 'email' => $email])
        ->call('save');

    $isValid ? $page->assertHasNoErrors() : $page->assertHasErrors('blocks.0.src');
})->with([
    'web address' => ['https://example.com/image.png', true],
    'light logo' => ['{{ logo }}', true],
    'dark logo' => ['{{logo_dark}}', true],
    'other tag' => ['{{ first_name }}', false],
    'not a web address' => ['javascript:alert(1)', false],
]);

test('a new layout starts with the logo in its header once one is uploaded, with the dark one in dark mode', function () {
    expect(EmailLayout::starterHtml())->not->toContain('{{ logo }}');

    uploadedLogo();

    expect(EmailLayout::starterHtml())->toContain('src="{{ logo }}"')
        ->not->toContain('{{ logo_dark }}');

    uploadedLogo(LogoVariant::Dark);

    expect(EmailLayout::starterHtml())->toContain('src="{{ logo_dark }}"')
        ->toContain('prefers-color-scheme: dark');
});

test('the logo tag is listed among the variables and cannot be the key of a custom field', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => EmailFormat::Markdown]);

    Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $email->campaign, 'email' => $email])
        ->assertSee('{{ logo }}')
        ->assertSee('{{ logo_dark }}');

    Livewire::test('pages::custom-fields.form-page')
        ->set('key', 'logo')
        ->call('save')
        ->assertHasErrors('key');
});

test('the built-in mail theme shows the logo in its header instead of the site name, with the dark one in dark mode', function () {
    $email = CampaignEmail::factory()->create(['format' => EmailFormat::Markdown, 'body' => 'Hello!']);
    $recipient = CampaignRecipient::factory()->for($email->campaign)->for(Subscriber::factory())->create();

    expect((new CampaignMail($email, $recipient))->render())->not->toContain('site-logo-light');

    $logoUrl = uploadedLogo();
    $html = (new CampaignMail($email, $recipient))->render();

    expect($html)->toContain('src="'.$logoUrl.'"')
        ->not->toContain('site-logo-dark');

    $darkUrl = uploadedLogo(LogoVariant::Dark);

    expect((new CampaignMail($email, $recipient))->render())
        ->toContain('src="'.$darkUrl.'"')
        ->toContain('prefers-color-scheme: dark');
});
