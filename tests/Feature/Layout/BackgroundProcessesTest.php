<?php

use App\Actions\TrackBackgroundProcesses;
use App\Enums\CampaignStatus;
use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\Looping;

beforeEach(function () {
    TrackBackgroundProcesses::resetWorkerThrottle();
});

/**
 * Run the heartbeat of the scheduler, the way `schedule:run` does.
 */
function runSchedulerHeartbeat(): void
{
    collect(app(Schedule::class)->events())
        ->sole(fn ($event): bool => $event->description === 'mailbat:heartbeat')
        ->run(app());
}

test('no warning is shown before the processes had the time to start', function () {
    $this->actingAs(superAdmin());
    config(['queue.default' => 'database']);

    $this->get(route('dashboard'))->assertOk()->assertDontSee('data-test="background-processes-notice"', false);

    $this->travel(4)->minutes();

    $this->get(route('dashboard'))->assertDontSee('data-test="background-processes-notice"', false);
});

test('a scheduler that never ran is warned about after a few minutes', function () {
    $this->actingAs(superAdmin());
    $this->get(route('dashboard'));

    $this->travel(TrackBackgroundProcesses::STALE_MINUTES + 1)->minutes();

    $this->get(route('dashboard'))
        ->assertSee('data-test="stopped-scheduler"', false)
        ->assertSee(__('background_processes.scheduler.never', ['minutes' => TrackBackgroundProcesses::STALE_MINUTES + 1]))
        ->assertSee('php artisan schedule:run');
});

test('the scheduler heartbeat keeps the warning away until it stops', function () {
    $this->actingAs(superAdmin());
    $this->travelTo('2027-03-01 10:00:00');
    runSchedulerHeartbeat();

    $this->travel(2)->minutes();
    $this->get(route('dashboard'))->assertDontSee('data-test="stopped-scheduler"', false);

    $this->travelTo('2027-03-01 10:10:00');
    $this->get(route('dashboard'))
        ->assertSee('data-test="stopped-scheduler"', false)
        ->assertSee(__('background_processes.scheduler.stopped', ['minutes' => 10, 'time' => now()->subMinutes(10)->translatedFormat(__('formats.datetime'))]));

    runSchedulerHeartbeat();
    $this->get(route('dashboard'))->assertDontSee('data-test="stopped-scheduler"', false);
});

test('the loops of a queue worker keep the worker warning away until it stops', function () {
    $this->actingAs(superAdmin());
    config(['queue.default' => 'database']);
    runSchedulerHeartbeat();
    event(new Looping('database', 'default'));

    $this->travel(TrackBackgroundProcesses::STALE_MINUTES - 1)->minutes();
    runSchedulerHeartbeat();
    $this->get(route('dashboard'))->assertDontSee('data-test="background-processes-notice"', false);

    $this->travel(2)->minutes();
    runSchedulerHeartbeat();
    $this->get(route('dashboard'))
        ->assertSee('data-test="stopped-worker"', false)
        ->assertDontSee('data-test="stopped-scheduler"', false)
        ->assertSee('php artisan queue:work');

    event(new Looping('database', 'default'));
    $this->get(route('dashboard'))->assertDontSee('data-test="stopped-worker"', false);
});

test('the worker is not watched when the queue runs the jobs right away', function () {
    $this->actingAs(superAdmin());
    config(['queue.default' => 'sync']);
    runSchedulerHeartbeat();
    $this->get(route('dashboard'));

    $this->travel(30)->minutes();
    runSchedulerHeartbeat();

    $this->get(route('dashboard'))->assertDontSee('data-test="background-processes-notice"', false);
});

test('the commands to check are shown only to those who manage the settings', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $this->get(route('dashboard'));
    $this->travel(TrackBackgroundProcesses::STALE_MINUTES + 1)->minutes();

    $this->get(route('dashboard'))
        ->assertSee('data-test="stopped-scheduler"', false)
        ->assertSee(__('background_processes.ask_admin'))
        ->assertDontSee('php artisan schedule:run');
});

test('the campaign page tells how many of its emails wait in the queue', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Active, 'started_at' => now()]);
    CampaignRecipient::factory()->count(2)->for($campaign)->create(['queued_at' => now()]);
    CampaignRecipient::factory()->for($campaign)->create(['queued_at' => null]);

    $this->get(route('campaigns.show', $campaign))
        ->assertSee('data-test="queued-emails"', false)
        ->assertSee(trans_choice('background_processes.queued', 2, ['count' => 2]));
});
