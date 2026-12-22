<?php

use App\Enums\ImportDuplicateStrategy;
use App\Enums\SubscriberImportStatus;
use App\Enums\SubscriberStatus;
use App\Jobs\ImportSubscribers;
use App\Mail\SubscriptionConfirmationMail;
use App\Models\MailingList;
use App\Models\Subscriber;
use App\Models\SubscriberImport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake(SubscriberImport::DISK);
    Mail::fake();
});

/**
 * Put the CSV text on the import disk and create an import of it.
 *
 * @param  array<string, mixed>  $attributes
 */
function importOf(string $csv, array $attributes = []): SubscriberImport
{
    Storage::disk(SubscriberImport::DISK)->put('subscriber-imports/test.csv', $csv);

    return SubscriberImport::factory()->create(['file_path' => 'subscriber-imports/test.csv', ...$attributes]);
}

test('the rows become subscribers, put on the chosen lists', function () {
    $lists = MailingList::factory()->count(2)->create();
    $subscriberImport = importOf("email,first_name\nAnna@Example.com,Anna\nbela@example.com,\n", [
        'mailing_list_ids' => $lists->pluck('id')->all(),
        'total_rows' => 2,
    ]);

    ImportSubscribers::dispatchSync($subscriberImport);

    $anna = Subscriber::where('email', 'anna@example.com')->sole();
    expect($anna)->first_name->toBe('Anna')->status->toBe(SubscriberStatus::Subscribed);
    expect(Subscriber::where('email', 'bela@example.com')->sole()->first_name)->toBeNull();
    expect($anna->mailingLists->pluck('id')->sort()->values()->all())->toBe($lists->pluck('id')->sort()->values()->all());
    expect($subscriberImport->fresh())
        ->status->toBe(SubscriberImportStatus::Completed)
        ->processed_rows->toBe(2)
        ->created_count->toBe(2)
        ->failed_count->toBe(0)
        ->file_path->toBeNull()
        ->finished_at->not->toBeNull();
    Storage::disk(SubscriberImport::DISK)->assertMissing('subscriber-imports/test.csv');
    Mail::assertNothingQueued();
});

test('the columns are read by their targets, the attributes under their headers', function () {
    $subscriberImport = importOf("Vezetéknév;E-mail;Város;Belső azonosító\nKovács;anna@example.com;Szeged;42\n", [
        'delimiter' => ';',
        'columns' => [
            ['header' => 'Vezetéknév', 'target' => 'last_name'],
            ['header' => 'E-mail', 'target' => 'email'],
            ['header' => 'Város', 'target' => 'attribute'],
            ['header' => 'Belső azonosító', 'target' => 'ignore'],
        ],
    ]);

    $subscriberImport->run();

    expect(Subscriber::sole())
        ->last_name->toBe('Kovács')
        ->email->toBe('anna@example.com')
        ->attributes->toBe(['Város' => 'Szeged']);
});

test('invalid, missing and repeated addresses fail with their line numbers', function () {
    $subscriberImport = importOf("email,first_name\nanna@example.com,Anna\nnot-an-email,Béla\n,Csaba\nANNA@example.com,Again\n");

    $subscriberImport->run();

    expect(Subscriber::count())->toBe(1);
    expect($subscriberImport->fresh())
        ->created_count->toBe(1)
        ->failed_count->toBe(3)
        ->failures->toBe([
            ['line' => 3, 'email' => 'not-an-email', 'reason' => 'invalid_email'],
            ['line' => 4, 'email' => '', 'reason' => 'missing_email'],
            ['line' => 5, 'email' => 'anna@example.com', 'reason' => 'duplicate_in_file'],
        ]);
});

test('an existing subscriber keeps its data when skipping, but is put on the lists', function () {
    $mailingList = MailingList::factory()->create();
    $subscriber = Subscriber::factory()->unsubscribed()->create(['email' => 'anna@example.com', 'first_name' => 'Anna']);
    $subscriberImport = importOf("email,first_name\nanna@example.com,Changed\n", ['mailing_list_ids' => [$mailingList->id]]);

    $subscriberImport->run();

    expect($subscriber->fresh())->first_name->toBe('Anna')->status->toBe(SubscriberStatus::Unsubscribed);
    expect($mailingList->subscribers()->whereKey($subscriber->id)->exists())->toBeTrue();
    expect($subscriberImport->fresh())->skipped_count->toBe(1)->created_count->toBe(0);
});

test('an existing subscriber is updated from the filled cells, keeping its status', function () {
    $subscriber = Subscriber::factory()->unsubscribed()->create([
        'email' => 'anna@example.com',
        'first_name' => 'Anna',
        'last_name' => 'Kovács',
        'attributes' => ['city' => 'Pécs', 'plan' => 'pro'],
    ]);
    $subscriberImport = importOf("email,first_name,last_name,city\nanna@example.com,Annamária,,Szeged\n", [
        'columns' => [
            ['header' => 'email', 'target' => 'email'],
            ['header' => 'first_name', 'target' => 'first_name'],
            ['header' => 'last_name', 'target' => 'last_name'],
            ['header' => 'city', 'target' => 'attribute'],
        ],
        'duplicate_strategy' => ImportDuplicateStrategy::Update,
    ]);

    $subscriberImport->run();

    expect($subscriber->fresh())
        ->first_name->toBe('Annamária')
        ->last_name->toBe('Kovács')
        ->attributes->toBe(['city' => 'Szeged', 'plan' => 'pro'])
        ->status->toBe(SubscriberStatus::Unsubscribed);
    expect($subscriberImport->fresh()->updated_count)->toBe(1);
});

test('new subscribers wait for confirmation and get the mail of the double opt-in lists when asked', function () {
    $doubleOptInList = MailingList::factory()->doubleOptIn()->create();
    $subscriberImport = importOf("email\nanna@example.com\n", ['mailing_list_ids' => [$doubleOptInList->id], 'sends_confirmation' => true]);

    $subscriberImport->run();

    expect(Subscriber::sole()->status)->toBe(SubscriberStatus::Unconfirmed);
    Mail::assertQueued(SubscriptionConfirmationMail::class, fn (SubscriptionConfirmationMail $mail): bool => $mail->hasTo('anna@example.com'));
});

test('without confirmation the new subscribers are subscribed and get no mail, even on a double opt-in list', function () {
    $doubleOptInList = MailingList::factory()->doubleOptIn()->create();
    $subscriberImport = importOf("email\nanna@example.com\n", ['mailing_list_ids' => [$doubleOptInList->id]]);

    $subscriberImport->run();

    expect(Subscriber::sole()->status)->toBe(SubscriberStatus::Subscribed);
    Mail::assertNothingQueued();
});

test('the separator is detected and a byte order mark or a Windows-1250 file is read correctly', function (string $content, string $expectedLastName) {
    Storage::disk(SubscriberImport::DISK)->put('subscriber-imports/test.csv', $content);
    $path = Storage::disk(SubscriberImport::DISK)->path('subscriber-imports/test.csv');

    // The keys are the line numbers of the file, so they are left out: the empty line shifts them.
    $rows = array_values(iterator_to_array(SubscriberImport::readCsvRows($path)));

    expect($rows)->toBe([
        ['email', 'last_name'],
        ['anna@example.com', $expectedLastName],
    ]);
})->with([
    'comma, UTF-8 with byte order mark' => ["\u{FEFF}email,last_name\nanna@example.com,Kővári\n", 'Kővári'],
    'semicolon, Windows-1250' => [iconv('UTF-8', 'CP1250', "email;last_name\r\nanna@example.com;Kővári\r\n"), 'Kővári'],
    'tab, with an empty line' => ["email\tlast_name\n\nanna@example.com\tŐry\n", 'Őry'],
]);

test('the rows are stored in chunks and the progress is counted', function () {
    $rows = collect(range(1, SubscriberImport::CHUNK_SIZE + 5))->map(fn (int $number): string => "person{$number}@example.com,")->implode("\n");
    $subscriberImport = importOf("email,first_name\n{$rows}\n", ['total_rows' => SubscriberImport::CHUNK_SIZE + 5]);

    $subscriberImport->run();

    expect(Subscriber::count())->toBe(SubscriberImport::CHUNK_SIZE + 5);
    expect($subscriberImport->fresh())->processed_rows->toBe(SubscriberImport::CHUNK_SIZE + 5)->progress()->toBe(100);
});

test('a failed import keeps its error and deletes the file', function () {
    $subscriberImport = importOf("email\nanna@example.com\n");

    (new ImportSubscribers($subscriberImport))->failed(new RuntimeException('Disk full'));

    expect($subscriberImport->fresh())
        ->status->toBe(SubscriberImportStatus::Failed)
        ->error->toBe('Disk full')
        ->file_path->toBeNull();
    Storage::disk(SubscriberImport::DISK)->assertMissing('subscriber-imports/test.csv');
});

test('a big file is imported in runs, each handing over to the next one where it stopped', function () {
    Queue::fake();
    $emails = array_map(fn (int $number): string => "user{$number}@example.com", range(1, SubscriberImport::CHUNK_SIZE + 5));
    $emails[SubscriberImport::CHUNK_SIZE + 2] = 'user1@example.com';
    $subscriberImport = importOf("email\n".implode("\n", $emails)."\n", ['total_rows' => count($emails)]);

    (new ImportSubscribers($subscriberImport, 0))->handle();

    expect($subscriberImport->fresh())
        ->status->toBe(SubscriberImportStatus::Processing)
        ->processed_rows->toBe(SubscriberImport::CHUNK_SIZE)
        ->and(Subscriber::count())->toBe(SubscriberImport::CHUNK_SIZE);
    Queue::assertPushed(ImportSubscribers::class, fn (ImportSubscribers $job): bool => $job->subscriberImport->is($subscriberImport)
        && $job->timeBudgetSeconds === 0.0);

    (new ImportSubscribers($subscriberImport->fresh(), 0))->handle();

    expect(Subscriber::count())->toBe(SubscriberImport::CHUNK_SIZE + 4);
    expect($subscriberImport->fresh())
        ->status->toBe(SubscriberImportStatus::Completed)
        ->processed_rows->toBe(SubscriberImport::CHUNK_SIZE + 5)
        ->created_count->toBe(SubscriberImport::CHUNK_SIZE + 4)
        ->failed_count->toBe(1)
        ->failures->toBe([['line' => SubscriberImport::CHUNK_SIZE + 4, 'email' => 'user1@example.com', 'reason' => 'duplicate_in_file']]);
    Queue::assertPushed(ImportSubscribers::class, 1);
});

test('a finished import is not run again', function (SubscriberImportStatus $status) {
    $subscriberImport = importOf("email\nanna@example.com\n", ['status' => $status]);

    (new ImportSubscribers($subscriberImport))->handle();

    expect(Subscriber::count())->toBe(0)
        ->and($subscriberImport->fresh()->status)->toBe($status);
})->with([
    'completed' => [SubscriberImportStatus::Completed],
    'failed' => [SubscriberImportStatus::Failed],
]);

test('a run of the import ends before the queue would hand it to another worker', function (string $connection) {
    expect(ImportSubscribers::TIME_BUDGET_SECONDS)->toBeLessThan(ImportSubscribers::TIMEOUT_SECONDS)
        ->and(ImportSubscribers::TIMEOUT_SECONDS)->toBeLessThan(config("queue.connections.{$connection}.retry_after"));
})->with(['database', 'redis', 'beanstalkd']);
