<?php

use App\Enums\Permission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * Store a failed job the way the queue worker does.
 */
function failedJob(string $displayName = 'App\\Jobs\\SendCampaignEmail', string $exception = "RuntimeException: SMTP is down\n#0 trace"): string
{
    $uuid = (string) Str::uuid();

    DB::table('failed_jobs')->insert([
        'uuid' => $uuid,
        'connection' => 'database',
        'queue' => 'default',
        'payload' => json_encode(['uuid' => $uuid, 'displayName' => $displayName, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => []]),
        'exception' => $exception,
        'failed_at' => now(),
    ]);

    return $uuid;
}

test('guests are redirected to the login page', function () {
    $this->get(route('failed-jobs.index'))->assertRedirect(route('login'));
});

test('users without the settings permission cannot see the failed jobs', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));

    $this->get(route('failed-jobs.index'))->assertForbidden();
});

test('the failed jobs are listed with their name and error', function () {
    $this->actingAs(superAdmin());
    failedJob();

    $this->get(route('failed-jobs.index'))
        ->assertOk()
        ->assertSee('App\Jobs\SendCampaignEmail')
        ->assertSee('RuntimeException: SMTP is down');
});

test('the page says when nothing has failed', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::failed-jobs.index-page')->assertSee(__('failed_jobs.empty'));
});

test('a failed job can be retried', function () {
    Queue::fake();
    $this->actingAs(superAdmin());
    $uuid = failedJob();

    Livewire::test('pages::failed-jobs.index-page')->call('retry', $uuid);

    $this->assertDatabaseMissing('failed_jobs', ['uuid' => $uuid]);
});

test('every failed job can be retried at once', function () {
    Queue::fake();
    $this->actingAs(superAdmin());
    failedJob();
    failedJob();

    Livewire::test('pages::failed-jobs.index-page')->call('retryAll');

    expect(DB::table('failed_jobs')->count())->toBe(0);
});

test('a failed job can be deleted after confirming', function () {
    $this->actingAs(superAdmin());
    $uuid = failedJob();
    $other = failedJob();

    Livewire::test('pages::failed-jobs.index-page')
        ->call('confirmDelete', $uuid)
        ->assertSet('jobToDelete', $uuid)
        ->call('delete')
        ->assertSet('jobToDelete', null);

    $this->assertDatabaseMissing('failed_jobs', ['uuid' => $uuid]);
    $this->assertDatabaseHas('failed_jobs', ['uuid' => $other]);
});

test('every failed job can be deleted at once', function () {
    $this->actingAs(superAdmin());
    failedJob();
    failedJob();

    Livewire::test('pages::failed-jobs.index-page')->call('deleteAll');

    expect(DB::table('failed_jobs')->count())->toBe(0);
});

test('viewing is allowed without the update permission, but the actions are not', function () {
    $this->actingAs(userWithPermissions(Permission::SettingsView));
    $uuid = failedJob();

    Livewire::test('pages::failed-jobs.index-page')
        ->assertOk()
        ->assertDontSeeHtml('data-test="retry-job"');

    foreach ([['retry', [$uuid]], ['confirmDelete', [$uuid]], ['retryAll', []], ['deleteAll', []]] as [$action, $parameters]) {
        Livewire::test('pages::failed-jobs.index-page')->call($action, ...$parameters)->assertForbidden();
    }

    $this->assertDatabaseHas('failed_jobs', ['uuid' => $uuid]);
});

test('other pages warn about failed jobs only those who may see them', function () {
    failedJob();

    $this->actingAs(superAdmin());
    $this->get(route('dashboard'))->assertSee('data-test="failed-jobs-notice"', false);
    $this->get(route('failed-jobs.index'))->assertDontSee('data-test="failed-jobs-notice"', false);

    $this->actingAs(userWithPermissions(Permission::SubscribersView));
    $this->get(route('dashboard'))->assertDontSee('data-test="failed-jobs-notice"', false);
});

test('no warning is shown while no job has failed', function () {
    $this->actingAs(superAdmin());

    $this->get(route('dashboard'))->assertDontSee('data-test="failed-jobs-notice"', false);
});
