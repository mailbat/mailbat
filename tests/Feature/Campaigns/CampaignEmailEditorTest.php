<?php

use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\EmailImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function editorFor(CampaignEmail $email): Testable
{
    return Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $email->campaign, 'email' => $email]);
}

test('the editor opens for the emails of the campaign with a preview', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['subject' => 'Welcome', 'body' => '# Hello there']);

    $this->get(route('campaigns.emails.edit', [$email->campaign, $email]))
        ->assertOk()
        ->assertSee('Welcome')
        ->assertSee('Hello there</h1>');

    $otherCampaign = Campaign::factory()->create();
    $this->get(route('campaigns.emails.edit', [$otherCampaign, $email]))->assertNotFound();
});

test('the editor needs the view permission, and only shows the content without the update permission', function () {
    $email = CampaignEmail::factory()->create();

    $this->actingAs(userWithPermissions())->get(route('campaigns.emails.edit', [$email->campaign, $email]))->assertForbidden();

    $this->actingAs(userWithPermissions(Permission::CampaignsView));

    editorFor($email)
        ->assertSee(__('campaigns.editor.read_only'))
        ->set('body', 'Changed')
        ->call('save')
        ->assertForbidden();

    expect($email->fresh()->body)->not->toBe('Changed');
});

test('a written email is saved with its format, and the preview follows the editor', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['subject' => 'Old', 'body' => 'Old text']);

    editorFor($email)
        ->call('setFormat', EmailFormat::Html->value)
        ->set('subject', ' New subject ')
        ->set('body', '<p>Fresh <strong>content</strong></p>')
        ->assertSee(__('campaigns.editor.unsaved'))
        ->assertSee('content</strong>')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDontSee(__('campaigns.editor.unsaved'));

    $email->refresh();

    expect($email->subject)->toBe('New subject')
        ->and($email->format)->toBe(EmailFormat::Html)
        ->and($email->body)->toBe('<p>Fresh <strong>content</strong></p>');
});

test('blocks can be added from the palette, moved, copied and removed', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => 'blocks', 'body' => '', 'blocks' => null]);

    $component = editorFor($email)
        ->call('addBlock', 'heading')
        ->call('sortBlock', 'new:button', 0)
        ->call('addBlock', 'not-a-block');

    expect(array_column($component->get('blocks'), 'type'))->toBe(['button', 'heading']);

    $headingId = $component->get('blocks')[1]['id'];

    $component->call('sortBlock', $headingId, 0)
        ->call('duplicateBlock', $headingId)
        ->call('moveBlock', $component->get('blocks')[2]['id'], -1);

    expect(array_column($component->get('blocks'), 'type'))->toBe(['heading', 'button', 'heading']);

    $component->call('removeBlock', $headingId);

    expect(array_column($component->get('blocks'), 'type'))->toBe(['button', 'heading']);
});

test('the blocks are validated and saved with only their own settings', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => 'blocks', 'body' => '', 'blocks' => null]);

    editorFor($email)
        ->call('save')
        ->assertHasErrors(['blocks' => 'required'])
        ->call('addBlock', 'button')
        ->set('blocks.0.url', 'javascript:alert(1)')
        ->set('blocks.0.label', '')
        ->call('save')
        ->assertHasErrors(['blocks.0.url', 'blocks.0.label' => 'required'])
        ->set('blocks.0.url', 'https://example.com')
        ->set('blocks.0.label', ' Buy ')
        ->set('blocks.0.onclick', 'evil()')
        ->call('addBlock', 'spacer')
        ->set('blocks.1.height', '40')
        ->call('save')
        ->assertHasNoErrors();

    $blocks = $email->fresh()->blocks;

    expect($blocks[0])->toMatchArray(['type' => 'button', 'label' => 'Buy', 'url' => 'https://example.com', 'align' => 'center'])
        ->and($blocks[0])->not->toHaveKey('onclick')
        ->and($blocks[1]['height'])->toBe(40);
});

test('a block of an unknown type is refused', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->blocks()->create();

    editorFor($email)
        ->set('blocks.0.type', 'script')
        ->call('save')
        ->assertHasErrors(['blocks.0.type']);
});

test('switching to the block editor starts it from the written text', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => 'markdown', 'body' => 'Hello **world**']);

    $component = editorFor($email)->call('setFormat', EmailFormat::Blocks->value);

    expect($component->get('blocks'))->toHaveCount(1)
        ->and($component->get('blocks')[0])->toMatchArray(['type' => 'text', 'text' => 'Hello **world**']);

    // The written text is kept, so switching back loses nothing.
    $component->call('setFormat', EmailFormat::Markdown->value)->assertSet('body', 'Hello **world**');
});

test('a sent broadcast email cannot be changed in the editor', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create(['type' => 'broadcast', 'status' => 'active', 'started_at' => now()]);
    $email = CampaignEmail::factory()->for($campaign)->create(['body' => 'Sent text', 'dispatched_at' => now()]);

    editorFor($email)
        ->assertSee(__('campaigns.editor.sent_locked'))
        ->assertDontSeeHtml('wire:click="save"')
        ->set('body', 'Changed')
        ->call('save');

    expect($email->fresh()->body)->toBe('Sent text');
});

test('an image can be uploaded into an image block, and is shown from the public disk', function () {
    Storage::fake('public', ['url' => config('app.url').'/storage']);
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => 'blocks', 'body' => '', 'blocks' => null]);

    $component = editorFor($email)->call('addBlock', 'image');
    $blockId = $component->get('blocks')[0]['id'];

    $component->set("imageUploads.$blockId", UploadedFile::fake()->image('summer-sale.png', 600, 300))
        ->assertHasNoErrors()
        ->assertSet('imageUploads', []);

    $block = $component->get('blocks')[0];
    $path = Str::after($block['src'], '/storage/');

    $image = EmailImage::sole();

    expect($path)->toStartWith('email-images/')
        ->and($image->path)->toBe($path)
        ->and($image->width)->toBe(600)
        ->and($image->user_id)->toBe(auth()->id())
        ->and($block['alt'])->toBe('summer sale');
    Storage::disk('public')->assertExists($path);

    $component->call('save')->assertHasNoErrors();

    expect($email->fresh()->blocks[0]['src'])->toBe($block['src']);
});

test('only images of the allowed types and size can be uploaded', function (UploadedFile $file) {
    Storage::fake('public', ['url' => config('app.url').'/storage']);
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => 'blocks', 'body' => '', 'blocks' => null]);

    $component = editorFor($email)->call('addBlock', 'image');
    $blockId = $component->get('blocks')[0]['id'];

    $component->set("imageUploads.$blockId", $file)->assertHasErrors("imageUploads.$blockId");

    expect($component->get('blocks')[0]['src'])->toBe('')
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'a document' => fn () => UploadedFile::fake()->create('offer.pdf', 100, 'application/pdf'),
    'an SVG' => fn () => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml'),
    'a too large image' => fn () => UploadedFile::fake()->image('huge.jpg')->size(6000),
]);

test('nothing is uploaded into a locked email or a block that is not an image', function () {
    Storage::fake('public', ['url' => config('app.url').'/storage']);
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->blocks()->create();

    editorFor($email)->set('imageUploads.b1', UploadedFile::fake()->image('a.png'));

    $campaign = Campaign::factory()->create(['type' => 'broadcast', 'status' => 'active', 'started_at' => now()]);
    $sent = CampaignEmail::factory()->for($campaign)->blocks([['id' => 'img', 'type' => 'image', 'src' => '', 'alt' => '', 'url' => '', 'align' => 'center']])
        ->create(['dispatched_at' => now()]);

    editorFor($sent)->set('imageUploads.img', UploadedFile::fake()->image('b.png'));

    expect(Storage::disk('public')->allFiles())->toBe([]);
});

test('an image of the library can be picked for an image block', function () {
    Storage::fake('public', ['url' => config('app.url').'/storage']);
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => 'blocks', 'body' => '', 'blocks' => null]);
    $banner = EmailImage::storeUpload(UploadedFile::fake()->image('spring-banner.jpg'));
    EmailImage::storeUpload(UploadedFile::fake()->image('logo.png'));

    $component = editorFor($email)->call('addBlock', 'image');
    $blockId = $component->get('blocks')[0]['id'];

    $component->call('openImageLibrary', $blockId)
        ->assertDispatched('open-modal', name: 'image-library')
        ->set('librarySearch', 'spring')
        ->assertSee('spring banner')
        ->assertDontSee('logo</span>', false)
        ->call('pickImage', $banner->id)
        ->assertDispatched('close-modal', name: 'image-library');

    expect($component->get('blocks')[0])->toMatchArray(['src' => $banner->url(), 'alt' => 'spring banner']);
});

test('the blocks can be collapsed, show a line of their content, and a block with an error opens', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->blocks()->create();

    editorFor($email)
        ->assertSeeHtml('data-test="block-collapse-all"')
        ->assertSeeHtml('data-test="toggle-block"')
        ->assertSeeHtml('– Visit the shop</span>')
        ->assertDontSeeHtml('x-init="collapsed = false"')
        ->set('blocks.2.url', 'not a link')
        ->call('save')
        ->assertHasErrors(['blocks.2.url'])
        ->assertSeeHtml('wire:key="block-b3-errors"');
});
