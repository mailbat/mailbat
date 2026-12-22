<?php

use App\Enums\ImportDuplicateStrategy;
use App\Enums\Permission;
use App\Enums\SubscriberImportStatus;
use App\Jobs\ImportSubscribers;
use App\Models\MailingList;
use App\Models\SubscriberImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake(SubscriberImport::DISK);
    Storage::fake('tmp-for-tests');
    Queue::fake();
});

function csvUpload(string $content, string $name = 'subscribers.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

test('the page needs the subscriber create permission', function () {
    $this->get(route('subscribers.import'))->assertRedirect(route('login'));

    $this->actingAs(userWithPermissions(Permission::SubscribersView))->get(route('subscribers.import'))->assertForbidden();
    $this->actingAs(userWithPermissions(Permission::SubscribersCreate))->get(route('subscribers.import'))->assertOk();
});

test('the uploaded file is read for its columns, guessed from the headers', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersCreate));

    $component = Livewire::test('pages::subscribers.import-page')
        ->set('file', csvUpload("E-mail cím;Keresztnév;Vezetéknév;Város\nanna@example.com;Anna;Kovács;Szeged\nbela@example.com;Béla;Nagy;Pécs\n"));

    $component->assertHasNoErrors()
        ->assertSet('delimiter', ';')
        ->assertSet('rowCount', 2)
        ->assertSet('columns', [
            ['header' => 'E-mail cím', 'target' => 'email'],
            ['header' => 'Keresztnév', 'target' => 'first_name'],
            ['header' => 'Vezetéknév', 'target' => 'last_name'],
            ['header' => 'Város', 'target' => 'ignore'],
        ])
        ->assertSee('Szeged, Pécs');
});

test('a file that is not a CSV, or has no rows under its header, is refused', function (UploadedFile $file) {
    $this->actingAs(userWithPermissions(Permission::SubscribersCreate));

    $component = Livewire::test('pages::subscribers.import-page')->set('file', $file);

    $component->assertHasErrors('file')->assertSet('file', null)->assertSet('columns', []);
})->with([
    'an image' => [fn () => UploadedFile::fake()->image('photo.png')],
    'only a header' => [fn () => csvUpload("email,first_name\n")],
]);

test('an empty file is refused as having no rows', function (string $content) {
    $this->actingAs(userWithPermissions(Permission::SubscribersCreate));

    $component = Livewire::test('pages::subscribers.import-page')->set('file', csvUpload($content));

    $component->assertHasErrors(['file' => __('subscriber_imports.file.empty')])->assertSet('file', null)->assertSet('columns', []);
})->with([
    'no bytes at all' => [''],
    'only empty lines' => ["\n\n  \n"],
    'only a byte order mark' => ["\xEF\xBB\xBF"],
    'only separators' => [",,,\n"],
]);

test('starting stores the file and queues the import with the chosen options', function () {
    $user = userWithPermissions(Permission::SubscribersCreate, Permission::SubscribersUpdate);
    $this->actingAs($user);
    $doubleOptInList = MailingList::factory()->doubleOptIn()->create();

    Livewire::test('pages::subscribers.import-page')
        ->set('file', csvUpload("email,city\nanna@example.com,Szeged\n", 'customers.csv'))
        ->set('columns.1.target', 'attribute')
        ->set('selectedLists', [$doubleOptInList->uuid])
        ->set('duplicateStrategy', ImportDuplicateStrategy::Update->value)
        ->set('sendsConfirmation', true)
        ->call('startImport')
        ->assertHasNoErrors()
        ->assertSet('file', null)
        ->assertSet('columns', []);

    $subscriberImport = SubscriberImport::sole();
    expect($subscriberImport)
        ->user_id->toBe($user->id)
        ->status->toBe(SubscriberImportStatus::Queued)
        ->file_name->toBe('customers.csv')
        ->columns->toBe([['header' => 'email', 'target' => 'email'], ['header' => 'city', 'target' => 'attribute']])
        ->mailing_list_ids->toBe([$doubleOptInList->id])
        ->duplicate_strategy->toBe(ImportDuplicateStrategy::Update)
        ->sends_confirmation->toBeTrue()
        ->total_rows->toBe(1);
    Storage::disk(SubscriberImport::DISK)->assertExists($subscriberImport->file_path);
    Queue::assertPushed(ImportSubscribers::class, fn (ImportSubscribers $job): bool => $job->subscriberImport->is($subscriberImport));
});

test('no confirmation is sent when no chosen list asks for it', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersCreate));

    Livewire::test('pages::subscribers.import-page')
        ->set('file', csvUpload("email\nanna@example.com\n"))
        ->set('selectedLists', [MailingList::factory()->create()->uuid])
        ->set('sendsConfirmation', true)
        ->call('startImport')
        ->assertHasNoErrors();

    expect(SubscriberImport::sole()->sends_confirmation)->toBeFalse();
});

test('exactly one email column is needed, and a name column may be chosen once', function (array $targets) {
    $this->actingAs(userWithPermissions(Permission::SubscribersCreate));

    $component = Livewire::test('pages::subscribers.import-page')
        ->set('file', csvUpload("a,b\nanna@example.com,Anna\n"))
        ->set('columns.0.target', $targets[0])
        ->set('columns.1.target', $targets[1])
        ->call('startImport');

    $component->assertHasErrors('columns');
    expect(SubscriberImport::count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'no email column' => [['first_name', 'last_name']],
    'two email columns' => [['email', 'email']],
    'two first name columns' => [['first_name', 'first_name']],
]);

test('an archived list cannot be chosen', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersCreate));

    Livewire::test('pages::subscribers.import-page')
        ->set('file', csvUpload("email\nanna@example.com\n"))
        ->set('selectedLists', [MailingList::factory()->archived()->create()->uuid])
        ->call('startImport')
        ->assertHasErrors('selectedLists.0');

    Queue::assertNothingPushed();
});

test('updating existing subscribers needs the update permission', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersCreate));

    Livewire::test('pages::subscribers.import-page')
        ->set('file', csvUpload("email\nanna@example.com\n"))
        ->set('duplicateStrategy', ImportDuplicateStrategy::Update->value)
        ->call('startImport')
        ->assertForbidden();

    Queue::assertNothingPushed();
});

test('the history lists the imports and their failed rows', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersCreate));
    $subscriberImport = SubscriberImport::factory()->completed()->create([
        'file_name' => 'old-customers.csv',
        'created_count' => 7,
        'failed_count' => 1,
        'failures' => [['line' => 3, 'email' => 'broken@', 'reason' => 'invalid_email']],
    ]);

    $component = Livewire::test('pages::subscribers.import-page');

    $component->assertSee('old-customers.csv')
        ->assertSee(SubscriberImportStatus::Completed->label())
        ->assertDontSee('wire:poll', false)
        ->call('showFailures', $subscriberImport->id)
        ->assertSee('broken@')
        ->assertSee(__('subscriber_imports.failures.reasons.invalid_email'));
});

test('the history keeps refreshing while an import runs', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersCreate));
    SubscriberImport::factory()->create(['status' => SubscriberImportStatus::Processing, 'total_rows' => 200, 'processed_rows' => 50]);

    $response = $this->get(route('subscribers.import'));

    $response->assertOk()->assertSee('wire:poll.2s', false)->assertSee('25%');
});
