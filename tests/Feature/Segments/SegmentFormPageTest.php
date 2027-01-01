<?php

use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\MailingList;
use App\Models\Segment;
use App\Models\Subscriber;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $segment = Segment::factory()->create();

    $this->get(route('segments.index'))->assertRedirect(route('login'));
    $this->get(route('segments.create'))->assertRedirect(route('login'));
    $this->get(route('segments.edit', $segment))->assertRedirect(route('login'));
});

test('the pages need the matching permissions', function () {
    $segment = Segment::factory()->create();
    $this->actingAs(userWithPermissions(Permission::SegmentsView));

    $this->get(route('segments.index'))->assertOk();
    $this->get(route('segments.create'))->assertForbidden();
    $this->get(route('segments.edit', $segment))->assertForbidden();
});

test('a segment can be created', function () {
    $this->actingAs(superAdmin());
    $list = MailingList::factory()->create(['name' => 'Customers']);

    Livewire::test('pages::segments.form-page')
        ->set('name', 'Budapest customers')
        ->set('match', 'all')
        ->set('conditions.0.field', 'attribute')
        ->set('conditions.0.key', 'city')
        ->set('conditions.0.operator', 'equals')
        ->set('conditions.0.value', 'Budapest')
        ->call('addCondition')
        ->set('conditions.1.field', 'list')
        ->set('conditions.1.operator', 'member')
        ->set('conditions.1.value', $list->uuid)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('segments.index'));

    $segment = Segment::sole();

    expect($segment->name)->toBe('Budapest customers')
        ->and($segment->conditions)->toBe([
            ['field' => 'attribute', 'key' => 'city', 'operator' => 'equals', 'value' => 'Budapest'],
            ['field' => 'list', 'key' => null, 'operator' => 'member', 'value' => $list->uuid],
        ]);
});

test('changing the field of a row resets its operator and value', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::segments.form-page')
        ->set('conditions.0.operator', 'starts_with')
        ->set('conditions.0.value', 'abc')
        ->set('conditions.0.field', 'campaign')
        ->assertSet('conditions.0.operator', 'opened')
        ->assertSet('conditions.0.value', '');
});

test('rows can be added and removed, but one always stays', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::segments.form-page')
        ->assertCount('conditions', 1)
        ->call('addCondition')
        ->assertCount('conditions', 2)
        ->call('removeCondition', 0)
        ->assertCount('conditions', 1)
        ->call('removeCondition', 0)
        ->assertCount('conditions', 1);
});

test('the conditions are validated', function () {
    $this->actingAs(superAdmin());
    Segment::factory()->create(['name' => 'Taken']);

    Livewire::test('pages::segments.form-page')
        ->set('name', 'Taken')
        ->set('conditions.0.field', 'attribute')
        ->set('conditions.0.key', 'bad"key')
        ->set('conditions.0.operator', 'contains')
        ->set('conditions.0.value', '')
        ->call('save')
        ->assertHasErrors(['name', 'conditions.0.key', 'conditions.0.value']);

    expect(Segment::count())->toBe(1);
});

test('an operator of another field, an unknown list and a malformed date are rejected', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::segments.form-page')
        ->set('name', 'Broken')
        ->set('conditions.0.operator', 'opened')
        ->set('conditions.0.value', 'x')
        ->call('save')
        ->assertHasErrors(['conditions.0.operator']);

    Livewire::test('pages::segments.form-page')
        ->set('name', 'Broken')
        ->set('conditions.0.field', 'list')
        ->set('conditions.0.operator', 'member')
        ->set('conditions.0.value', 'not-a-list')
        ->call('save')
        ->assertHasErrors(['conditions.0.value']);

    Livewire::test('pages::segments.form-page')
        ->set('name', 'Broken')
        ->set('conditions.0.field', 'created_at')
        ->set('conditions.0.operator', 'before')
        ->set('conditions.0.value', '12/31/2026')
        ->call('save')
        ->assertHasErrors(['conditions.0.value']);

    expect(Segment::count())->toBe(0);
});

test('operators that need no value are saved without one', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::segments.form-page')
        ->set('name', 'With a name')
        ->set('conditions.0.field', 'first_name')
        ->set('conditions.0.operator', 'is_set')
        ->set('conditions.0.value', 'left over')
        ->call('save')
        ->assertHasNoErrors();

    expect(Segment::sole()->conditions)->toBe([['field' => 'first_name', 'key' => null, 'operator' => 'is_set', 'value' => null]]);
});

test('the preview counts the subscribers who match the form as it stands', function () {
    $this->actingAs(superAdmin());
    Subscriber::factory()->create(['email' => 'anna@example.com']);
    Subscriber::factory()->create(['email' => 'bela@test.hu']);

    Livewire::test('pages::segments.form-page')
        ->set('conditions.0.operator', 'contains')
        ->set('conditions.0.value', 'example')
        ->assertSee(trans_choice('segments.form.preview_count', 1, ['count' => 1]))
        ->assertSee('anna@example.com')
        ->assertDontSee('bela@test.hu')
        ->set('conditions.0.value', 'nobody')
        ->assertSee(trans_choice('segments.form.preview_count', 0, ['count' => 0]));
});

test('a segment can be edited', function () {
    $this->actingAs(superAdmin());
    $segment = Segment::factory()->create(['name' => 'Old name']);

    Livewire::test('pages::segments.form-page', ['segment' => $segment])
        ->assertSet('name', 'Old name')
        ->set('name', 'New name')
        ->set('match', 'any')
        ->call('save')
        ->assertHasNoErrors();

    expect($segment->fresh()->name)->toBe('New name')
        ->and($segment->fresh()->match->value)->toBe('any');
});

test('the name of a segment can stay when it is saved again', function () {
    $this->actingAs(superAdmin());
    $segment = Segment::factory()->create(['name' => 'Same']);

    Livewire::test('pages::segments.form-page', ['segment' => $segment])
        ->call('save')
        ->assertHasNoErrors();
});

test('only the permitted users can save', function () {
    $this->actingAs(userWithPermissions(Permission::SegmentsView));

    Livewire::test('pages::segments.form-page')
        ->set('name', 'Nope')
        ->call('save')
        ->assertForbidden();
});

test('a campaign segment can only be a started campaign for a behaviour condition', function () {
    $this->actingAs(superAdmin());
    $draft = Campaign::factory()->create(['name' => 'Draft campaign']);
    $started = Campaign::factory()->create(['name' => 'Started campaign', 'status' => 'active']);

    Livewire::test('pages::segments.form-page')
        ->set('conditions.0.field', 'campaign')
        ->assertSee('Started campaign')
        ->assertDontSee('Draft campaign');
});

test('the new kinds of value are validated', function (array $row, string $value) {
    $this->actingAs(superAdmin());

    Livewire::test('pages::segments.form-page')
        ->set('name', 'Broken')
        ->set('conditions.0.field', $row['field'])
        ->set('conditions.0.key', $row['key'] ?? '')
        ->set('conditions.0.operator', $row['operator'])
        ->set('conditions.0.value', $value)
        ->call('save')
        ->assertHasErrors(['conditions.0.value']);
})->with([
    'a number of days that is no number' => [['field' => 'created_at', 'operator' => 'within_last_days'], 'thirty'],
    'no days' => [['field' => 'activity', 'operator' => 'not_opened_within_days'], '0'],
    'a number that is no number' => [['field' => 'attribute', 'key' => 'orders', 'operator' => 'greater_than'], 'many'],
    'an unknown status' => [['field' => 'status', 'operator' => 'equals'], 'sleeping'],
]);

test('an inactivity segment is saved', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::segments.form-page')
        ->set('name', 'Inactive for 90 days')
        ->set('conditions.0.field', 'activity')
        ->set('conditions.0.operator', 'not_opened_within_days')
        ->set('conditions.0.value', '90')
        ->call('save')
        ->assertHasNoErrors();

    expect(Segment::sole()->conditions)->toBe([['field' => 'activity', 'key' => null, 'operator' => 'not_opened_within_days', 'value' => '90']]);
});

test('choosing an operator of another kind of value clears the value', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::segments.form-page')
        ->set('conditions.0.field', 'created_at')
        ->set('conditions.0.operator', 'before')
        ->set('conditions.0.value', '2027-01-01')
        ->set('conditions.0.operator', 'after')
        ->assertSet('conditions.0.value', '2027-01-01')
        ->set('conditions.0.operator', 'within_last_days')
        ->assertSet('conditions.0.value', '');
});
