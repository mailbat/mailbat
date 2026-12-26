<?php

use App\Enums\SubscriberStatus;
use App\Models\Subscriber;
use Database\Seeders\SubscriberSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('subscribers get a uuid while keeping an incrementing id', function () {
    $subscriber = Subscriber::factory()->create();

    expect(Str::isUuid($subscriber->uuid))->toBeTrue()
        ->and($subscriber->id)->toBeInt()
        ->and(Subscriber::factory()->create()->uuid)->not->toBe($subscriber->uuid);
});

test('only the email address is required', function () {
    $subscriber = Subscriber::create(['email' => 'anna@example.com'])->fresh();

    expect($subscriber->first_name)->toBeNull()
        ->and($subscriber->last_name)->toBeNull()
        ->and($subscriber->attributes)->toBeNull()
        ->and($subscriber->status)->toBe(SubscriberStatus::Subscribed);
});

test('email addresses are unique', function () {
    Subscriber::factory()->create(['email' => 'anna@example.com']);

    Subscriber::factory()->create(['email' => 'anna@example.com']);
})->throws(UniqueConstraintViolationException::class);

test('the status is cast to the enum', function () {
    $subscriber = Subscriber::factory()->create(['status' => 'bounced']);

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Bounced)
        ->and(DB::table('subscribers')->value('status'))->toBe('bounced');
});

test('custom attributes are stored as json and read back as an array', function () {
    $subscriber = Subscriber::factory()->create([
        'attributes' => ['company' => 'Mailbat Kft.', 'city' => 'Győr', 'employees' => 12, 'tags' => ['vip']],
    ]);

    expect(json_decode(DB::table('subscribers')->value('attributes'), true))
        ->toBe(['company' => 'Mailbat Kft.', 'city' => 'Győr', 'employees' => 12, 'tags' => ['vip']]);

    $subscriber = $subscriber->fresh();

    expect($subscriber->attributes)->toBe(['company' => 'Mailbat Kft.', 'city' => 'Győr', 'employees' => 12, 'tags' => ['vip']])
        ->and($subscriber->email)->not->toBeNull();

    $subscriber->attributes = [...$subscriber->attributes, 'city' => 'Budapest'];
    $subscriber->save();

    expect($subscriber->fresh()->attributes['city'])->toBe('Budapest')
        ->and($subscriber->fresh()->toArray()['attributes']['company'])->toBe('Mailbat Kft.');
});

test('the factory states set the status and clear the details', function () {
    expect(Subscriber::factory()->unconfirmed()->create()->status)->toBe(SubscriberStatus::Unconfirmed)
        ->and(Subscriber::factory()->unsubscribed()->create()->status)->toBe(SubscriberStatus::Unsubscribed)
        ->and(Subscriber::factory()->bounced()->create()->status)->toBe(SubscriberStatus::Bounced);

    $subscriber = Subscriber::factory()->withoutDetails()->create();

    expect($subscriber->first_name)->toBeNull()
        ->and($subscriber->attributes)->toBeNull();
});

test('the seeder creates subscribers in every status', function () {
    $this->seed(SubscriberSeeder::class);

    expect(Subscriber::count())->toBe(63)
        ->and(Subscriber::distinct()->pluck('status')->map->value->sort()->values()->all())
        ->toBe(['bounced', 'subscribed', 'unconfirmed', 'unsubscribed']);
});

test('statuses have translated labels', function () {
    expect(SubscriberStatus::Unsubscribed->label())->toBe(__('subscribers.statuses.unsubscribed'));
});
