<?php

use App\Enums\CampaignDeliveryStatus;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\ConsentSource;
use App\Enums\DelayUnit;
use App\Enums\SubscriberStatus;
use App\Jobs\SendCampaignEmail;
use App\Mail\CampaignMail;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;

beforeEach(function () {
    Mail::fake();
    $this->freezeSecond();
});

/**
 * A running campaign for one list with one subscriber: a welcome email right away, then a second one a day later.
 *
 * @return array{0: Campaign, 1: MailingList, 2: Subscriber}
 */
function runningCampaign(CampaignType $type = CampaignType::Drip): array
{
    $mailingList = MailingList::factory()->create();
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $mailingList->subscribers()->attach($subscriber);

    $campaign = Campaign::factory()->create(['type' => $type]);
    $campaign->mailingLists()->attach($mailingList);
    CampaignEmail::factory()->for($campaign)->after(0, DelayUnit::Minutes)->create(['subject' => 'Welcome', 'position' => 1]);
    CampaignEmail::factory()->for($campaign)->after(1, DelayUnit::Days)->create(['subject' => 'Day two', 'position' => 2]);

    $campaign->start();

    return [$campaign, $mailingList, $subscriber];
}

test('the scheduler runs every minute', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('campaigns:send-due');
});

test('the emails go out one after the other, each after its wait, and are recorded', function () {
    [$campaign] = runningCampaign();

    $this->artisan('campaigns:send-due')->assertSuccessful();

    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail) => $mail->hasTo('anna@example.com') && $mail->campaignEmail->subject === 'Welcome');
    Mail::assertSentCount(1);

    $recipient = $campaign->recipients()->sole();
    expect($recipient->nextEmail->subject)->toBe('Day two')
        ->and($recipient->next_send_at->equalTo(now()->addDay()))->toBeTrue()
        ->and($campaign->deliveries()->sole())
        ->subject->toBe('Welcome')
        ->status->toBe(CampaignDeliveryStatus::Sent);

    $this->travel(23)->hours();
    $this->artisan('campaigns:send-due');
    Mail::assertSentCount(1);

    $this->travel(1)->hours();
    $this->artisan('campaigns:send-due');
    Mail::assertSentCount(2);

    $recipient->refresh();
    expect($recipient->status)->toBe(CampaignRecipientStatus::Completed)
        ->and($recipient->next_campaign_email_id)->toBeNull()
        ->and($campaign->deliveries()->count())->toBe(2);

    $this->travel(7)->days();
    $this->artisan('campaigns:send-due');
    Mail::assertSentCount(2);
});

test('a due recipient is queued only once', function () {
    Queue::fake();
    [$campaign] = runningCampaign();

    $this->artisan('campaigns:send-due');
    $this->artisan('campaigns:send-due');

    Queue::assertPushedTimes(SendCampaignEmail::class, 1);
    expect($campaign->recipients()->sole()->next_send_at)->toBeNull();
});

test('nothing is sent while the campaign is paused', function () {
    [$campaign] = runningCampaign();
    $campaign->pause();

    $this->artisan('campaigns:send-due');

    Mail::assertNothingSent();
});

test('a job of a campaign paused after it was queued sends nothing and waits for the resume', function () {
    Queue::fake();
    [$campaign] = runningCampaign();
    $this->artisan('campaigns:send-due');
    $campaign->pause();

    (new SendCampaignEmail($campaign->recipients()->sole()))->handle();

    Mail::assertNothingSent();
    expect($campaign->recipients()->sole()->next_send_at)->not->toBeNull();
});

test('subscribers who joined the lists later are enrolled, and their waits start then', function () {
    [$campaign, $mailingList] = runningCampaign();
    $this->artisan('campaigns:send-due');

    $this->travel(5)->hours();
    $latecomer = Subscriber::factory()->create(['email' => 'late@example.com']);
    $mailingList->subscribers()->attach($latecomer);

    $this->artisan('campaigns:send-due');

    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail) => $mail->hasTo('late@example.com') && $mail->campaignEmail->subject === 'Welcome');
    expect($campaign->recipients()->where('subscriber_id', $latecomer->id)->sole()->next_send_at->equalTo(now()->addDay()))->toBeTrue();
});

test('recipients who unsubscribed or left the lists drop out', function () {
    [$campaign, $mailingList, $subscriber] = runningCampaign();
    $leaver = Subscriber::factory()->create();
    $mailingList->subscribers()->attach($leaver);
    $campaign->enrollNewSubscribers();

    $subscriber->update(['status' => SubscriberStatus::Unsubscribed]);
    $mailingList->subscribers()->detach($leaver);

    $this->artisan('campaigns:send-due');

    Mail::assertNothingSent();
    expect($campaign->recipients()->pluck('status')->unique()->all())->toBe([CampaignRecipientStatus::Cancelled]);

    // They are not enrolled again either.
    $mailingList->subscribers()->attach($leaver);
    expect($campaign->enrollNewSubscribers())->toBe(0);
});

test('a send that keeps failing is recorded and the sequence goes on', function () {
    Queue::fake();
    [$campaign] = runningCampaign();
    $this->artisan('campaigns:send-due');

    (new SendCampaignEmail($campaign->recipients()->sole()))->failed(new RuntimeException('Connection refused'));

    $recipient = $campaign->recipients()->sole();
    expect($campaign->deliveries()->sole())
        ->status->toBe(CampaignDeliveryStatus::Failed)
        ->error->toBe('Connection refused')
        ->and($recipient->nextEmail->subject)->toBe('Day two')
        ->and($recipient->next_send_at->equalTo(now()->addDay()))->toBeTrue();
});

test('a retried job does not send the same email twice', function () {
    Queue::fake();
    [$campaign] = runningCampaign();
    $this->artisan('campaigns:send-due');
    $recipient = $campaign->recipients()->sole();

    (new SendCampaignEmail($recipient))->handle();
    $recipient->update(['next_campaign_email_id' => $campaign->emails()->first()->id, 'next_send_at' => null]);
    (new SendCampaignEmail($recipient->fresh()))->handle();

    Mail::assertSentCount(1);
    expect($campaign->deliveries()->count())->toBe(1)
        ->and($recipient->fresh()->nextEmail->subject)->toBe('Day two');
});

test('an email whose sending was interrupted is taken as sent and not sent again', function (Closure $runJob) {
    Queue::fake();
    [$campaign] = runningCampaign();
    $this->artisan('campaigns:send-due');
    $recipient = $campaign->recipients()->sole();
    CampaignDelivery::factory()->sending()->for($recipient, 'recipient')->create(['campaign_email_id' => $recipient->next_campaign_email_id]);

    $runJob(new SendCampaignEmail($recipient));

    Mail::assertNothingSent();
    expect($campaign->deliveries()->sole())
        ->status->toBe(CampaignDeliveryStatus::Sent)
        ->error->toContain('interrupted')
        ->and($recipient->fresh()->nextEmail->subject)->toBe('Day two');
})->with([
    'retried' => fn (SendCampaignEmail $job) => $job->handle(),
    'out of attempts' => fn (SendCampaignEmail $job) => $job->failed(new RuntimeException('Job has timed out')),
]);

test('an email the mail server refused is left to the next attempt', function () {
    Queue::fake();
    [$campaign] = runningCampaign();
    $this->artisan('campaigns:send-due');
    $recipient = $campaign->recipients()->sole();
    Mail::shouldReceive('to->send')->once()->andThrow(new TransportException('Connection refused'));

    expect(fn () => (new SendCampaignEmail($recipient))->handle())->toThrow(TransportException::class, 'Connection refused');

    expect($campaign->deliveries()->count())->toBe(0)
        ->and($recipient->fresh()->nextEmail->subject)->toBe('Welcome');
});

test('a drip campaign keeps running after everyone got every email, and new subscribers start from the beginning', function () {
    [$campaign, $mailingList] = runningCampaign();

    $this->artisan('campaigns:send-due');
    $this->travel(1)->days();
    $this->artisan('campaigns:send-due');

    expect($campaign->recipients()->sole()->status)->toBe(CampaignRecipientStatus::Completed)
        ->and($campaign->fresh()->status)->toBe(CampaignStatus::Active);

    $mailingList->subscribers()->attach(Subscriber::factory()->create(['email' => 'late@example.com']));
    $this->travel(3)->days();
    $this->artisan('campaigns:send-due');

    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail) => $mail->hasTo('late@example.com') && $mail->campaignEmail->subject === 'Welcome');
    expect($campaign->fresh()->status)->toBe(CampaignStatus::Active);
});

test('a broadcast sends each email at its fixed time to everyone on the lists then, and is completed after the last', function () {
    [$campaign, $mailingList] = runningCampaign(CampaignType::Broadcast);
    $anna = $campaign->recipients()->sole();

    // The welcome is due at the start.
    $this->artisan('campaigns:send-due');

    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail) => $mail->hasTo('anna@example.com') && $mail->campaignEmail->subject === 'Welcome');
    expect($campaign->emails()->first()->dispatched_at->equalTo(now()))->toBeTrue()
        ->and($anna->fresh()->nextEmail->subject)->toBe('Day two')
        ->and($anna->fresh()->next_send_at)->toBeNull();

    // A subscriber who joins later only gets the emails still to come.
    $this->travel(5)->hours();
    $mailingList->subscribers()->attach(Subscriber::factory()->create(['email' => 'late@example.com']));
    $this->artisan('campaigns:send-due');

    Mail::assertSentCount(1);

    // Day two goes out a day after the start (not a day after anyone's enrolment), to both.
    $this->travel(19)->hours();
    $this->artisan('campaigns:send-due');

    Mail::assertSentCount(3);
    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail) => $mail->hasTo('late@example.com') && $mail->campaignEmail->subject === 'Day two');
    Mail::assertNotSent(CampaignMail::class, fn (CampaignMail $mail) => $mail->hasTo('late@example.com') && $mail->campaignEmail->subject === 'Welcome');

    $campaign->refresh();
    expect($campaign->status)->toBe(CampaignStatus::Completed)
        ->and($campaign->completed_at->equalTo(now()))->toBeTrue();

    // A completed campaign enrolls nobody new and sends nothing more.
    $mailingList->subscribers()->attach(Subscriber::factory()->create());
    $this->travel(1)->days();
    $this->artisan('campaigns:send-due');

    Mail::assertSentCount(3);
    expect($campaign->recipients()->count())->toBe(2);
});

test('a broadcast pause pushes the schedule back by its length', function () {
    [$campaign] = runningCampaign(CampaignType::Broadcast);
    $this->artisan('campaigns:send-due');
    $dayTwo = $campaign->emails()->get()->last();

    $this->travel(2)->hours();
    $campaign->pause();
    $this->travel(3)->days();
    $campaign->fresh()->resume();

    $campaign->refresh();
    expect($campaign->paused_seconds)->toBe(3 * 86400)
        ->and($campaign->broadcastTimeOf($dayTwo)->equalTo($campaign->started_at->copy()->addDays(4)))->toBeTrue();

    $this->artisan('campaigns:send-due');
    Mail::assertSentCount(1);

    $this->travel(22)->hours();
    $this->artisan('campaigns:send-due');
    Mail::assertSentCount(2);
});

test('a broadcast is completed after its last email even if nobody is on the lists any more', function () {
    [$campaign, , $subscriber] = runningCampaign(CampaignType::Broadcast);
    $subscriber->update(['status' => SubscriberStatus::Unsubscribed]);

    $this->artisan('campaigns:send-due');

    expect($campaign->recipients()->sole()->status)->toBe(CampaignRecipientStatus::Cancelled)
        ->and($campaign->fresh()->status)->toBe(CampaignStatus::Active);

    $this->travel(1)->days();
    $this->artisan('campaigns:send-due');

    Mail::assertNothingSent();
    expect($campaign->fresh()->status)->toBe(CampaignStatus::Completed);
});

test('the next broadcast email waits until the previous one reached everyone', function () {
    Queue::fake();
    [$campaign] = runningCampaign(CampaignType::Broadcast);
    $campaign->emails()->get()->last()->update(['delay_value' => 0]);

    $this->artisan('campaigns:send-due');
    $this->artisan('campaigns:send-due');

    Queue::assertPushedTimes(SendCampaignEmail::class, 1);
    expect($campaign->emails()->whereNotNull('dispatched_at')->count())->toBe(1);
});

test('a double opt-in list sends its campaign only to the memberships that are confirmed or need no confirmation', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $mailingList->subscribers()->attach(Subscriber::factory()->create(['email' => 'waiting@example.com']), ConsentSource::Form->membership('Footer form'));
    $mailingList->subscribers()->attach(Subscriber::factory()->create(['email' => 'confirmed@example.com']), ConsentSource::Form->membership('Footer form'));
    $mailingList->subscribers()->updateExistingPivot(Subscriber::where('email', 'confirmed@example.com')->value('id'), ['confirmed_at' => now()]);
    $mailingList->subscribers()->attach(Subscriber::factory()->create(['email' => 'vouched@example.com']), ConsentSource::Admin->membership('Admin'));
    $campaign = Campaign::factory()->create();
    $campaign->mailingLists()->attach($mailingList);
    CampaignEmail::factory()->for($campaign)->after(0, DelayUnit::Minutes)->create(['position' => 1]);
    $campaign->start();

    $this->artisan('campaigns:send-due');

    Mail::assertSentCount(2);
    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail): bool => $mail->hasTo('confirmed@example.com'));
    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail): bool => $mail->hasTo('vouched@example.com'));
});

test('a recipient left only with an unconfirmed double opt-in list drops out', function () {
    [$campaign, $mailingList, $subscriber] = runningCampaign();
    $doubleOptInList = MailingList::factory()->doubleOptIn()->create();
    $campaign->mailingLists()->attach($doubleOptInList);
    $doubleOptInList->subscribers()->attach($subscriber, ConsentSource::Form->membership('Footer form'));

    $mailingList->subscribers()->detach($subscriber);
    $this->artisan('campaigns:send-due');

    Mail::assertNothingSent();
    expect($campaign->recipients()->sole()->status)->toBe(CampaignRecipientStatus::Cancelled);
});

test('a list the subscriber unsubscribed from sends them no campaign, even while they get the mail of other lists', function () {
    [$campaign, $mailingList, $subscriber] = runningCampaign();
    $mailingList->subscribers()->updateExistingPivot($subscriber->id, ['unsubscribed_at' => now()]);

    $this->artisan('campaigns:send-due');

    Mail::assertNothingSent();
    expect($campaign->recipients()->sole()->status)->toBe(CampaignRecipientStatus::Cancelled);
});
