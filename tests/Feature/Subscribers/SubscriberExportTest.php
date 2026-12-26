<?php

use App\Enums\ImportColumnTarget;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Testing\TestResponse;

/**
 * The rows of a downloaded CSV, its byte order mark dropped.
 *
 * @return list<list<string>>
 */
function csvRowsOf(TestResponse $response, string $delimiter = ';'): array
{
    $content = (string) preg_replace('/^\x{FEFF}/u', '', $response->streamedContent());
    $lines = array_filter(explode("\n", $content), fn (string $line): bool => $line !== '');

    return array_values(array_map(fn (string $line): array => str_getcsv($line, $delimiter, '"', ''), $lines));
}

test('exporting needs the export permission', function () {
    $mailingList = MailingList::factory()->create();

    $this->get(route('subscribers.export'))->assertRedirect(route('login'));

    $this->actingAs(userWithPermissions(Permission::SubscribersView, Permission::ListsView));
    $this->get(route('subscribers.export'))->assertForbidden();
    $this->get(route('lists.export', $mailingList))->assertForbidden();

    $this->actingAs(userWithPermissions(Permission::SubscribersExport));
    $this->get(route('subscribers.export'))->assertOk();
    $this->get(route('lists.export', $mailingList))->assertForbidden();
});

test('every subscriber is exported with the lists and a column per custom attribute', function () {
    $this->travelTo('2026-12-21 10:00:00');
    $this->actingAs(userWithPermissions(Permission::SubscribersExport));
    $newsletter = MailingList::factory()->create(['name' => 'Newsletter']);
    $offers = MailingList::factory()->create(['name' => 'Offers']);
    $anna = Subscriber::factory()->create(['email' => 'anna@example.com', 'last_name' => 'Kovács', 'first_name' => 'Anna', 'attributes' => ['city' => 'Szeged', 'tags' => ['a', 'b']]]);
    $anna->mailingLists()->attach([$offers->id, $newsletter->id]);
    Subscriber::factory()->unsubscribed()->withoutDetails()->create(['email' => 'bela@example.com', 'attributes' => ['plan' => 'pro']]);

    $response = $this->get(route('subscribers.export'));

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertDownload(__('subscribers.export.file_name').'-2026-12-21.csv');
    expect($response->streamedContent())->toStartWith("\u{FEFF}");
    expect(csvRowsOf($response))->toBe([
        [__('subscribers.export.columns.email'), __('subscribers.export.columns.last_name'), __('subscribers.export.columns.first_name'), __('subscribers.export.columns.status'), __('subscribers.export.columns.lists'), __('subscribers.export.columns.created_at'), 'city', 'plan', 'tags'],
        ['anna@example.com', 'Kovács', 'Anna', SubscriberStatus::Subscribed->label(), 'Newsletter, Offers', '2026-12-21 10:00:00', 'Szeged', '', '["a","b"]'],
        ['bela@example.com', '', '', SubscriberStatus::Unsubscribed->label(), '', '2026-12-21 10:00:00', '', 'pro', ''],
    ]);
});

test('the export follows the status filter and the search of the subscribers page', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersExport));
    Subscriber::factory()->create(['email' => 'anna.kiss@example.com', 'first_name' => 'Anna', 'last_name' => 'Kiss']);
    Subscriber::factory()->unsubscribed()->create(['email' => 'anna.nagy@example.com', 'first_name' => 'Anna', 'last_name' => 'Nagy']);
    Subscriber::factory()->create(['email' => 'bela@example.com', 'first_name' => 'Béla', 'last_name' => 'Kiss']);

    $response = $this->get(route('subscribers.export', ['status' => 'subscribed', 'search' => 'Kiss Anna']));

    expect(array_column(array_slice(csvRowsOf($response), 1), 0))->toBe(['anna.kiss@example.com']);
});

test('an unknown status filter is ignored', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersExport));
    Subscriber::factory()->count(2)->create();

    $response = $this->get(route('subscribers.export', ['status' => "'; drop table subscribers"]));

    expect(csvRowsOf($response))->toHaveCount(3);
});

test('a list is exported with its members and the date they were added', function () {
    $this->actingAs(userWithPermissions(Permission::ListsView, Permission::SubscribersExport));
    $mailingList = MailingList::factory()->create(['name' => 'Havi hírlevél']);
    $member = Subscriber::factory()->create(['email' => 'anna@example.com']);
    Subscriber::factory()->create(['email' => 'not-a-member@example.com']);
    $this->travelTo('2026-12-01 08:30:00');
    $mailingList->subscribers()->attach($member);
    $this->travelBack();

    $response = $this->get(route('lists.export', $mailingList));

    $response->assertOk()->assertDownload('havi-hirlevel-'.now()->format('Y-m-d').'.csv');
    $rows = csvRowsOf($response);
    expect($rows[0])->toContain(__('subscribers.export.columns.added_to_list'))->not->toContain(__('subscribers.export.columns.lists'));
    expect($rows)->toHaveCount(2)
        ->and($rows[1][0])->toBe('anna@example.com')
        ->and($rows[1][4])->toBe('2026-12-01 08:30:00');
});

test('the standard format is comma separated without a byte order mark', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersExport));
    Subscriber::factory()->create(['email' => 'anna@example.com', 'last_name' => 'Kovács, Dr.']);

    $response = $this->get(route('subscribers.export', ['format' => 'standard']));

    expect($response->streamedContent())->not->toStartWith("\u{FEFF}");
    expect(csvRowsOf($response, ',')[1][1])->toBe('Kovács, Dr.');
});

test('cells a spreadsheet would run as formulas are written as text', function (string $name) {
    $this->actingAs(userWithPermissions(Permission::SubscribersExport));
    Subscriber::factory()->create(['email' => 'anna@example.com', 'first_name' => $name]);

    $response = $this->get(route('subscribers.export'));

    expect(csvRowsOf($response)[1][2])->toBe("'".$name);
})->with([
    'equals' => ['=HYPERLINK("https://evil.example","Click")'],
    'plus' => ['+1+1'],
    'minus' => ['-1+1'],
    'at' => ['@SUM(A1)'],
]);

test('an exported file can be imported again', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersExport));
    Subscriber::factory()->create(['email' => 'anna@example.com', 'first_name' => 'Anna', 'last_name' => 'Kovács']);

    $header = csvRowsOf($this->get(route('subscribers.export')))[0];

    expect(array_map(fn (string $header): string => ImportColumnTarget::guessFor($header)->value, array_slice($header, 0, 3)))
        ->toBe(['email', 'last_name', 'first_name']);
});

test('the export buttons are shown only with the export permission', function () {
    $mailingList = MailingList::factory()->create();

    $this->actingAs(userWithPermissions(Permission::SubscribersView, Permission::ListsView));
    $this->get(route('subscribers.index'))->assertOk()->assertDontSee('data-test="export-menu-button"', false);
    $this->get(route('lists.subscribers', $mailingList))->assertOk()->assertDontSee('data-test="export-menu-button"', false);

    $this->actingAs(userWithPermissions(Permission::SubscribersView, Permission::ListsView, Permission::SubscribersExport));
    $this->get(route('subscribers.index', ['status' => 'subscribed']))
        ->assertOk()
        ->assertSee(e(route('subscribers.export', ['status' => 'subscribed'])).'&amp;format=excel', false);
    $this->get(route('lists.subscribers', $mailingList))
        ->assertOk()
        ->assertSee(e(route('lists.export', $mailingList)).'?format=standard', false);
});
