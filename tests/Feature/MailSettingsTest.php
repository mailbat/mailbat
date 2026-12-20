<?php

use App\Models\Setting;
use Illuminate\Database\QueryException;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/**
 * Resolve a fresh mail manager, as the next request (or a restarted queue worker) would.
 */
function freshMailManager(): MailManager
{
    app()->forgetInstance('mail.manager');
    app()->forgetInstance('mailer');
    Mail::clearResolvedInstances();

    return app('mail.manager');
}

test('without mail settings the .env configuration is kept', function () {
    $defaultMailer = config('mail.default');
    $smtpHost = config('mail.mailers.smtp.host');
    $fromAddress = config('mail.from.address');

    freshMailManager();

    expect(config('mail.default'))->toBe($defaultMailer)
        ->and(config('mail.mailers.smtp.host'))->toBe($smtpHost)
        ->and(config('mail.from.address'))->toBe($fromAddress);
});

test('the stored mail settings configure the smtp mailer and the sender', function () {
    Setting::setValue('mail.host', 'smtp.example.com');
    Setting::setValue('mail.port', 2587);
    Setting::setValue('mail.encryption', 'tls');
    Setting::setValue('mail.username', 'mailer@example.com');
    Setting::setValue('mail.password', 'smtp-secret', encrypted: true);
    Setting::setValue('mail.from_address', 'noreply@example.com');
    Setting::setValue('mail.from_name', 'Mailbat');

    $transport = freshMailManager()->mailer()->getSymfonyTransport();

    expect(config('mail.default'))->toBe('smtp')
        ->and(config('mail.from'))->toBe(['address' => 'noreply@example.com', 'name' => 'Mailbat'])
        ->and(config('mail.mailers.smtp.require_tls'))->toBeTrue()
        ->and($transport)->toBeInstanceOf(EsmtpTransport::class)
        ->and($transport->getStream()->getHost())->toBe('smtp.example.com')
        ->and($transport->getStream()->getPort())->toBe(2587)
        ->and($transport->getStream()->isTLS())->toBeFalse()
        ->and($transport->getUsername())->toBe('mailer@example.com')
        ->and($transport->getPassword())->toBe('smtp-secret');
});

test('ssl encryption connects over implicit tls', function () {
    Setting::setValue('mail.host', 'smtp.example.com');
    Setting::setValue('mail.port', 465);
    Setting::setValue('mail.encryption', 'ssl');

    $transport = freshMailManager()->mailer()->getSymfonyTransport();

    expect(config('mail.mailers.smtp.scheme'))->toBe('smtps')
        ->and($transport->getStream()->isTLS())->toBeTrue();
});

test('no encryption turns off automatic starttls', function () {
    Setting::setValue('mail.host', 'smtp.example.com');
    Setting::setValue('mail.encryption', 'none');

    $transport = freshMailManager()->mailer()->getSymfonyTransport();

    expect(config('mail.mailers.smtp.auto_tls'))->toBeFalse()
        ->and($transport->isAutoTls())->toBeFalse();
});

test('settings left empty keep their .env values', function () {
    $defaultMailer = config('mail.default');
    $smtpHost = config('mail.mailers.smtp.host');
    $fromAddress = config('mail.from.address');

    Setting::setValue('mail.host', null);
    Setting::setValue('mail.from_address', null);
    Setting::setValue('mail.from_name', 'Mailbat');

    freshMailManager();

    expect(config('mail.default'))->toBe($defaultMailer)
        ->and(config('mail.mailers.smtp.host'))->toBe($smtpHost)
        ->and(config('mail.from.address'))->toBe($fromAddress)
        ->and(config('mail.from.name'))->toBe('Mailbat');
});

test('mail is sent from the stored sender', function () {
    Setting::setValue('mail.from_address', 'noreply@example.com');
    Setting::setValue('mail.from_name', 'Mailbat');

    freshMailManager();

    Mail::raw('Hello', fn ($message) => $message->to('user@example.com')->subject('Test'));

    $sentMessage = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();

    expect($sentMessage->getFrom()[0]->getAddress())->toBe('noreply@example.com')
        ->and($sentMessage->getFrom()[0]->getName())->toBe('Mailbat');
});

test('a missing settings table keeps the .env configuration', function () {
    Exceptions::fake();
    $smtpHost = config('mail.mailers.smtp.host');
    Schema::drop('settings');

    freshMailManager();

    expect(config('mail.mailers.smtp.host'))->toBe($smtpHost);
    Exceptions::assertReported(QueryException::class);
});

test('saving the mail settings restarts the queue workers', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page')
        ->call('save');

    expect(Cache::get('illuminate:queue:restart'))->toBeNull();

    Livewire::test('pages::system-settings.index-page', ['group' => 'mail'])
        ->set('values.mail.host', 'smtp.example.com')
        ->call('save')
        ->assertHasNoErrors();

    expect(Cache::get('illuminate:queue:restart'))->not->toBeNull();
});
