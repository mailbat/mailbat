<?php

use App\Actions\MediaStorage;
use App\Models\EmailImage;
use App\Models\Setting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('public', ['url' => config('app.url').'/storage']);
});

/**
 * Fill in the connection of the Storage tab and choose where the new images go.
 */
function useImageStorage(string $storage = 's3'): void
{
    Setting::setValue('storage.s3_bucket', 'mailbat-private');
    Setting::setValue('storage.s3_access_key', 'AKIAEXAMPLE');
    Setting::setValue('storage.s3_secret_key', 'secret', encrypted: true);
    Setting::setValue('media.storage', $storage);
}

test('with the storage chosen, new images are stored there and deleted from there', function () {
    useImageStorage();
    $storage = Storage::fake(MediaStorage::DISK, ['url' => 'https://images.example.com']);
    $this->actingAs(superAdmin());

    Livewire::test('pages::images.index-page')
        ->assertSeeHtml('data-test="image-storage"')
        ->assertSee(__('images.stored_in_s3'))
        ->set('uploads', [UploadedFile::fake()->image('banner.png', 600, 200)])
        ->assertHasNoErrors();

    $image = EmailImage::sole();
    expect($image->disk)->toBe(MediaStorage::DISK)
        ->and($image->url())->toStartWith('https://images.example.com/email-images/')
        ->and(Storage::disk('public')->allFiles())->toBe([]);
    $storage->assertExists($image->path);

    $image->delete();

    $storage->assertMissing($image->path);
});

test('the images already uploaded stay where they are', function () {
    $localImage = EmailImage::factory()->create();
    useImageStorage();
    Storage::fake(MediaStorage::DISK);

    expect($localImage->fresh()->disk)->toBe('public')
        ->and($localImage->fresh()->url())->toStartWith(config('app.url').'/storage/');
});

test('without the connection of the Storage tab, new images stay on the server', function () {
    Setting::setValue('media.storage', 's3');
    $this->actingAs(superAdmin());

    Livewire::test('pages::images.index-page')
        ->assertSee(__('images.stored_locally'))
        ->set('uploads', [UploadedFile::fake()->image('banner.png')]);

    expect(EmailImage::sole()->disk)->toBe('public');

    Livewire::test('pages::system-settings.index-page', ['group' => 'media'])
        ->assertSeeHtml('data-test="media-not-configured"');
});

test('the disk of the images is built from the settings', function (array $settings, string $expectedUrl) {
    useImageStorage();
    Setting::setValue('storage.s3_prefix', 'mailbat/');
    foreach ($settings as $name => $value) {
        Setting::setValue($name, $value);
    }

    expect(Storage::disk(MediaStorage::DISK)->url('email-images/banner.png'))->toBe($expectedUrl);
})->with([
    'a public address' => [['media.public_url' => 'https://cdn.example.com/'], 'https://cdn.example.com/mailbat/email-images/banner.png'],
    'a bucket of its own on a path-style storage' => [
        ['storage.s3_endpoint' => 'https://minio.example.com', 'storage.s3_path_style' => 'enabled', 'media.s3_bucket' => 'mailbat-public'],
        'https://minio.example.com/mailbat-public/mailbat/email-images/banner.png',
    ],
]);

test('the image storage is tried the way a mail client loads the images', function () {
    useImageStorage();
    $storage = Storage::fake(MediaStorage::DISK, ['url' => 'https://images.example.com']);
    Http::fake(fn ($request) => Http::response((string) $storage->get(str_replace('https://images.example.com/', '', $request->url()))));
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page', ['group' => 'media'])
        ->call('checkMediaStorage')
        ->assertDispatched('toast', variant: 'success');

    expect($storage->allFiles())->toBe([]);
});

test('an image storage the mail clients cannot load from is told apart', function () {
    useImageStorage();
    $storage = Storage::fake(MediaStorage::DISK, ['url' => 'https://images.example.com']);
    Http::fake(['*' => Http::response('AccessDenied', 403)]);

    $error = app(MediaStorage::class)->check();

    expect($error)->toContain('HTTP 403')
        ->and($storage->allFiles())->toBe([]);
});
