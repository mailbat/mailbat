<?php

use App\Enums\SettingField;
use App\Enums\SubscriberImportStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Models\BounceEvent;
use App\Models\Setting;
use App\Models\SubscriberImport;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->freezeSecond();
});

/**
 * Store a failed job the way the queue worker does, failed the given number of days ago.
 */
function failedJobFailedDaysAgo(int $days): string
{
    $uuid = (string) Str::uuid();

    DB::table('failed_jobs')->insert([
        'uuid' => $uuid,
        'connection' => 'database',
        'queue' => 'default',
        'payload' => json_encode(['uuid' => $uuid, 'displayName' => 'App\\Jobs\\SendWebhook', 'data' => []]),
        'exception' => 'RuntimeException: Connection refused',
        'failed_at' => now()->subDays($days),
    ]);

    return $uuid;
}

test('the old records are deleted every night', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('mailbat:prune');
});

test('the log records older than the default periods are deleted, the recent ones are kept', function () {
    $oldWebhookDelivery = WebhookDelivery::factory()->create(['status' => WebhookDeliveryStatus::Succeeded, 'created_at' => now()->subDays(31)]);
    $recentWebhookDelivery = WebhookDelivery::factory()->create(['status' => WebhookDeliveryStatus::Failed, 'created_at' => now()->subDays(29)]);
    $oldBounceEvent = BounceEvent::factory()->create(['created_at' => now()->subDays(366)]);
    $recentBounceEvent = BounceEvent::factory()->create(['created_at' => now()->subDays(364)]);
    $oldImport = SubscriberImport::factory()->completed()->create(['finished_at' => now()->subDays(91)]);
    $recentImport = SubscriberImport::factory()->completed()->create(['finished_at' => now()->subDays(89)]);
    $oldFailedJob = failedJobFailedDaysAgo(31);
    $recentFailedJob = failedJobFailedDaysAgo(29);

    $this->artisan('mailbat:prune')->assertSuccessful();

    $this->assertModelMissing($oldWebhookDelivery);
    $this->assertModelExists($recentWebhookDelivery);
    $this->assertModelMissing($oldBounceEvent);
    $this->assertModelExists($recentBounceEvent);
    $this->assertModelMissing($oldImport);
    $this->assertModelExists($recentImport);
    $this->assertDatabaseMissing('failed_jobs', ['uuid' => $oldFailedJob]);
    $this->assertDatabaseHas('failed_jobs', ['uuid' => $recentFailedJob]);
});

test('webhook calls waiting for a retry and imports still running are kept, however old', function () {
    $pendingWebhookDelivery = WebhookDelivery::factory()->create(['status' => WebhookDeliveryStatus::Pending, 'created_at' => now()->subYear()]);
    $runningImport = SubscriberImport::factory()->create(['status' => SubscriberImportStatus::Processing, 'created_at' => now()->subYear()]);

    $this->artisan('mailbat:prune')->assertSuccessful();

    $this->assertModelExists($pendingWebhookDelivery);
    $this->assertModelExists($runningImport);
});

test('the periods of the system settings are used', function () {
    Setting::setValue(SettingField::RetentionWebhookDeliveries->value, 7);
    Setting::setValue(SettingField::RetentionFailedJobs->value, 7);
    $oldWebhookDelivery = WebhookDelivery::factory()->create(['status' => WebhookDeliveryStatus::Succeeded, 'created_at' => now()->subDays(8)]);
    $recentWebhookDelivery = WebhookDelivery::factory()->create(['status' => WebhookDeliveryStatus::Succeeded, 'created_at' => now()->subDays(6)]);
    $oldFailedJob = failedJobFailedDaysAgo(8);
    $recentFailedJob = failedJobFailedDaysAgo(6);

    $this->artisan('mailbat:prune')->assertSuccessful();

    $this->assertModelMissing($oldWebhookDelivery);
    $this->assertModelExists($recentWebhookDelivery);
    $this->assertDatabaseMissing('failed_jobs', ['uuid' => $oldFailedJob]);
    $this->assertDatabaseHas('failed_jobs', ['uuid' => $recentFailedJob]);
});

test('an emptied period keeps the records forever', function () {
    foreach ([SettingField::RetentionWebhookDeliveries, SettingField::RetentionBounceEvents, SettingField::RetentionSubscriberImports, SettingField::RetentionFailedJobs] as $field) {
        Setting::setValue($field->value, null);
    }
    $webhookDelivery = WebhookDelivery::factory()->create(['status' => WebhookDeliveryStatus::Succeeded, 'created_at' => now()->subYears(5)]);
    $bounceEvent = BounceEvent::factory()->create(['created_at' => now()->subYears(5)]);
    $import = SubscriberImport::factory()->completed()->create(['finished_at' => now()->subYears(5)]);
    $failedJob = failedJobFailedDaysAgo(5 * 365);

    $this->artisan('mailbat:prune')->assertSuccessful();

    $this->assertModelExists($webhookDelivery);
    $this->assertModelExists($bounceEvent);
    $this->assertModelExists($import);
    $this->assertDatabaseHas('failed_jobs', ['uuid' => $failedJob]);
});

test('the periods are set on the data retention tab, as whole days, and can be emptied', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page')
        ->call('selectGroup', 'retention')
        ->assertSet('values.retention.webhook_deliveries', 30)
        ->assertSet('values.retention.bounce_events', 365)
        ->set('values.retention.webhook_deliveries', '0')
        ->set('values.retention.failed_jobs', 'a week')
        ->call('save')
        ->assertHasErrors(['values.retention.webhook_deliveries', 'values.retention.failed_jobs'])
        ->set('values.retention.webhook_deliveries', '14')
        ->set('values.retention.failed_jobs', '')
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::getValue(SettingField::RetentionWebhookDeliveries->value))->toBe(14)
        ->and(Setting::hasValue(SettingField::RetentionFailedJobs->value))->toBeTrue()
        ->and(Setting::retentionDays(SettingField::RetentionFailedJobs))->toBeNull();
});
