<?php

use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\Segment;
use App\Models\Subscriber;
use Illuminate\Database\QueryException;
use Livewire\Livewire;

test('the segments are listed with the number of subscribers in them', function () {
    $this->actingAs(superAdmin());
    Subscriber::factory()->count(3)->create();
    Segment::factory()->create(['name' => 'Everyone']);

    $this->get(route('segments.index'))
        ->assertOk()
        ->assertSee('<title>'.__('segments.meta.title').' - '.config('app.name').'</title>', false)
        ->assertSee('Everyone');

    Livewire::test('pages::segments.index-page')
        ->assertSeeInOrder(['Everyone', '3']);
});

test('segments can be searched by name', function () {
    $this->actingAs(superAdmin());
    Segment::factory()->create(['name' => 'Budapest']);
    Segment::factory()->create(['name' => 'Debrecen']);

    Livewire::test('pages::segments.index-page')
        ->set('search', 'Buda')
        ->assertSee('Budapest')
        ->assertDontSee('Debrecen');
});

test('a segment can be deleted after confirming', function () {
    $this->actingAs(superAdmin());
    $segment = Segment::factory()->create(['name' => 'Gone']);

    Livewire::test('pages::segments.index-page')
        ->call('confirmDelete', $segment->uuid)
        ->assertSet('segmentToDelete', $segment->uuid)
        ->call('delete')
        ->assertSet('segmentToDelete', null);

    expect(Segment::count())->toBe(0);
});

test('a segment used by a campaign cannot be deleted', function () {
    $this->actingAs(superAdmin());
    $segment = Segment::factory()->create();
    Campaign::factory()->create(['segment_id' => $segment->id]);

    Livewire::test('pages::segments.index-page')
        ->call('confirmDelete', $segment->uuid)
        ->assertSet('segmentToDelete', null);

    expect(Segment::count())->toBe(1);
});

test('a segment that a campaign started to use after the confirmation is kept', function () {
    $this->actingAs(superAdmin());
    $segment = Segment::factory()->create();

    $component = Livewire::test('pages::segments.index-page')->call('confirmDelete', $segment->uuid);

    Campaign::factory()->create(['segment_id' => $segment->id]);

    $component->call('delete');

    expect(Segment::count())->toBe(1);
});

test('the database does not let a segment in use go either', function () {
    $segment = Segment::factory()->create();
    Campaign::factory()->create(['segment_id' => $segment->id]);

    expect(fn () => $segment->delete())->toThrow(QueryException::class);
});

test('without the delete permission nothing can be deleted', function () {
    $this->actingAs(userWithPermissions(Permission::SegmentsView));
    $segment = Segment::factory()->create();

    Livewire::test('pages::segments.index-page')
        ->assertDontSeeHtml('data-test="delete-segment"')
        ->call('confirmDelete', $segment->uuid)
        ->assertForbidden();
});

test('the segments sit in the lists menu', function () {
    $this->actingAs(userWithPermissions(Permission::SegmentsView));

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSeeInOrder([__('Lists'), __('Segments')])
        ->assertSee(route('segments.index'));

    $this->actingAs(userWithPermissions(Permission::SubscribersView));

    $this->get(route('dashboard'))->assertDontSee(route('segments.index'));
});
