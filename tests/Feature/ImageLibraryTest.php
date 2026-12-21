<?php

use App\Enums\Permission;
use App\Models\CampaignEmail;
use App\Models\EmailImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('public', ['url' => config('app.url').'/storage']);
});

test('the library lists the images, newest first, and can be searched', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    EmailImage::factory()->create(['name' => 'old logo', 'created_at' => now()->subDay()]);
    EmailImage::factory()->create(['name' => 'summer banner']);

    $this->get(route('images.index'))->assertOk()->assertSeeInOrder(['summer banner', 'old logo']);

    Livewire::test('pages::images.index-page')
        ->set('search', 'banner')
        ->assertSee('summer banner')
        ->assertDontSee('old logo')
        ->assertDontSeeHtml('wire:click="confirmDelete');
});

test('the library needs the campaign view permission', function () {
    $this->actingAs(userWithPermissions())->get(route('images.index'))->assertForbidden();
});

test('several images can be uploaded at once', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::images.index-page')
        ->set('uploads', [UploadedFile::fake()->image('first.png', 300, 200), UploadedFile::fake()->image('second.jpg')])
        ->assertHasNoErrors()
        ->assertSet('uploads', [])
        ->assertSee('first')
        ->assertSee('300 × 200');

    expect(EmailImage::count())->toBe(2);
    EmailImage::all()->each(fn (EmailImage $image) => Storage::disk('public')->assertExists($image->path));
});

test('nothing is stored if an upload is not an allowed image, or without the update permission', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::images.index-page')
        ->set('uploads', [UploadedFile::fake()->image('fine.png'), UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])
        ->assertHasErrors('uploads.1');

    $this->actingAs(userWithPermissions(Permission::CampaignsView));

    Livewire::test('pages::images.index-page')
        ->set('uploads', [UploadedFile::fake()->image('fine.png')])
        ->assertForbidden();

    expect(EmailImage::count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

test('an unused image can be deleted together with its file', function () {
    $this->actingAs(superAdmin());
    $image = EmailImage::storeUpload(UploadedFile::fake()->image('unused.png'));

    Livewire::test('pages::images.index-page')
        ->call('confirmDelete', $image->id)
        ->assertDispatched('open-modal', name: 'delete-image')
        ->call('deleteImage')
        ->assertDispatched('close-modal', name: 'delete-image');

    expect(EmailImage::count())->toBe(0);
    Storage::disk('public')->assertMissing($image->path);
});

test('an image used in an email cannot be deleted, and the emails using it are listed', function (string $format) {
    $this->actingAs(superAdmin());
    $image = EmailImage::storeUpload(UploadedFile::fake()->image('used.png'));
    $email = $format === 'blocks'
        ? CampaignEmail::factory()->blocks([['id' => 'i', 'type' => 'image', 'src' => $image->url(), 'alt' => '', 'url' => '', 'align' => 'center']])->create(['subject' => 'Spring news'])
        : CampaignEmail::factory()->create(['format' => 'html', 'body' => '<img src="'.$image->url().'">', 'subject' => 'Spring news']);

    Livewire::test('pages::images.index-page')
        ->call('confirmDelete', $image->id)
        ->assertSee(__('images.in_use_message', ['name' => 'used']))
        ->assertSee('Spring news')
        ->assertSee($email->campaign->name)
        ->call('deleteImage');

    expect($image->fresh())->not->toBeNull();
    Storage::disk('public')->assertExists($image->path);
})->with(['blocks', 'html']);

test('the copy button copies the image URL given to Alpine, not an uncompiled Blade directive', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $image = EmailImage::factory()->create();

    $response = $this->get(route('images.index'));

    // Blade does not compile directives in the attributes of a component tag, so @js there reaches the browser as it is.
    $response->assertOk()
        ->assertSee('imageUrl: '.e(Js::from($image->url())), false)
        ->assertDontSee('@js(', false);
});
