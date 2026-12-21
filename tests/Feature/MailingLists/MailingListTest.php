<?php

use App\Models\MailingList;
use App\Models\Subscriber;
use Database\Seeders\MailingListSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('lists get a uuid and are neither double opt-in nor archived by default', function () {
    $mailingList = MailingList::create(['name' => 'Hírlevél'])->fresh();

    expect(Str::isUuid($mailingList->uuid))->toBeTrue()
        ->and($mailingList->description)->toBeNull()
        ->and($mailingList->requires_double_opt_in)->toBeFalse()
        ->and($mailingList->is_archived)->toBeFalse();
});

test('the factory states set double opt-in and archiving', function () {
    expect(MailingList::factory()->doubleOptIn()->create()->requires_double_opt_in)->toBeTrue()
        ->and(MailingList::factory()->archived()->create()->is_archived)->toBeTrue();
});

test('subscribers can be put on lists, in both directions', function () {
    $newsletter = MailingList::factory()->create();
    $customers = MailingList::factory()->create();
    $anna = Subscriber::factory()->create();
    $peter = Subscriber::factory()->create();

    $newsletter->subscribers()->attach([$anna->id, $peter->id]);
    $anna->mailingLists()->attach($customers);

    expect($newsletter->subscribers->modelKeys())->toEqualCanonicalizing([$anna->id, $peter->id])
        ->and($anna->mailingLists->modelKeys())->toEqualCanonicalizing([$newsletter->id, $customers->id])
        ->and($peter->mailingLists->modelKeys())->toBe([$newsletter->id])
        ->and($newsletter->subscribers->first()->pivot->created_at)->not->toBeNull();
});

test('a subscriber can be on a list only once', function () {
    $mailingList = MailingList::factory()->create();
    $subscriber = Subscriber::factory()->create();

    $mailingList->subscribers()->attach($subscriber);
    $mailingList->subscribers()->attach($subscriber);
})->throws(UniqueConstraintViolationException::class);

test('deleting a list or a subscriber removes their memberships only', function () {
    $newsletter = MailingList::factory()->create();
    $customers = MailingList::factory()->create();
    $anna = Subscriber::factory()->create();
    $peter = Subscriber::factory()->create();
    $newsletter->subscribers()->attach([$anna->id, $peter->id]);
    $customers->subscribers()->attach([$anna->id]);

    $anna->delete();

    expect(DB::table('mailing_list_subscriber')->pluck('subscriber_id')->all())->toBe([$peter->id]);

    $newsletter->delete();

    expect(DB::table('mailing_list_subscriber')->count())->toBe(0)
        ->and($peter->fresh())->not->toBeNull()
        ->and($customers->fresh())->not->toBeNull();
});

test('the seeder creates lists and puts the subscribers on them', function () {
    Subscriber::factory()->count(10)->create();

    $this->seed(MailingListSeeder::class);

    $newsletter = MailingList::where('name', 'Hírlevél')->sole();

    expect(MailingList::count())->toBe(3)
        ->and($newsletter->requires_double_opt_in)->toBeTrue()
        ->and($newsletter->subscribers)->toHaveCount(10)
        ->and(MailingList::where('name', 'Ügyfelek')->sole()->subscribers)->toHaveCount(5)
        ->and(MailingList::where('is_archived', true)->count())->toBe(1);
});
