<?php

use App\Enums\ApiAbility;
use App\Enums\EmailFormat;
use App\Enums\TransactionalMessageStatus;
use App\Jobs\SendTransactionalMessage;
use App\Mail\TransactionalMail;
use App\Models\ApiToken;
use App\Models\BlockedAddress;
use App\Models\EmailTemplate;
use App\Models\Sender;
use App\Models\Subscriber;
use App\Models\TransactionalMessage;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * A token with the given abilities (sending transactional emails by default), and its plain text.
 *
 * @param  list<ApiAbility>  $abilities
 * @return array{0: ApiToken, 1: string}
 */
function transactionalToken(array $abilities = [ApiAbility::TransactionalSend]): array
{
    return ApiToken::issue(User::factory()->create(), 'Web shop', array_map(fn (ApiAbility $ability): string => $ability->value, $abilities));
}

function passwordReminderTemplate(array $attributes = []): EmailTemplate
{
    return EmailTemplate::factory()->create([
        'subject' => 'Your new password, {{ first_name|friend }}',
        'format' => EmailFormat::Html,
        'body' => '<p>Hi {{ first_name|there }}, order {{ order.number }}: <a href="{{ reset_url }}">reset</a> {{ note }}</p>',
        ...$attributes,
    ]);
}

beforeEach(function () {
    Storage::fake(TransactionalMessage::ATTACHMENT_DISK);
});

test('sending needs a token with the ability', function () {
    $this->postJson(route('api.v1.tx.store'))->assertUnauthorized();

    [, $plainText] = transactionalToken([ApiAbility::SubscribersWrite]);

    $this->withToken($plainText)->postJson(route('api.v1.tx.store'), ['template' => passwordReminderTemplate()->uuid, 'to' => 'anna@example.com'])
        ->assertForbidden();
});

test('the template is sent to the address with the data of the call', function () {
    Mail::fake();
    [, $plainText] = transactionalToken();
    $template = passwordReminderTemplate();

    $response = $this->withToken($plainText)->postJson(route('api.v1.tx.store'), [
        'template' => $template->uuid,
        'to' => ' Anna@Example.com ',
        'data' => ['first_name' => 'Anna', 'order' => ['number' => 1042], 'reset_url' => 'https://shop.example/reset?t=abc&x=1', 'note' => '<b>bold</b>'],
    ])->assertStatus(202)->assertJsonPath('data.status', 'queued')->assertJsonPath('data.template', $template->uuid);

    $message = TransactionalMessage::sole();

    expect($response->json('data.id'))->toBe($message->uuid)
        ->and($message)->status->toBe(TransactionalMessageStatus::Sent)->to->toBe('anna@example.com')->data->toBeNull()->sent_at->not->toBeNull();

    Mail::assertSent(TransactionalMail::class, function (TransactionalMail $mail): bool {
        $html = $mail->render();

        return $mail->hasTo('anna@example.com')
            && $mail->envelope()->subject === 'Your new password, Anna'
            && str_contains($html, 'Hi Anna, order 1042')
            && str_contains($html, 'href="https://shop.example/reset?t=abc&amp;x=1"')
            && str_contains($html, '&lt;b&gt;bold&lt;/b&gt;')
            && ! str_contains($html, __('subscriptions.unsubscribe.mail.link'));
    });
});

test('the subscriber with the address fills in the tags the call leaves out, and the call can set the subject', function () {
    Queue::fake();
    Subscriber::factory()->create(['email' => 'anna@example.com', 'first_name' => 'Anna', 'attributes' => ['note' => 'VIP']]);
    [, $plainText] = transactionalToken();

    $this->withToken($plainText)->postJson(route('api.v1.tx.store'), ['template' => passwordReminderTemplate()->uuid, 'to' => 'anna@example.com', 'subject' => 'Reset for {{ first_name }}'])
        ->assertStatus(202);

    $mail = new TransactionalMail(TransactionalMessage::sole(), EmailTemplate::sole());

    expect($mail->envelope()->subject)->toBe('Reset for Anna')
        ->and($mail->render())->toContain('Hi Anna, order :')->toContain('VIP');
});

test('the email goes out through the sender the call names', function () {
    Mail::fake();
    $sender = Sender::factory()->create();
    [, $plainText] = transactionalToken();

    $this->withToken($plainText)->postJson(route('api.v1.tx.store'), ['template' => passwordReminderTemplate()->uuid, 'to' => 'anna@example.com', 'sender' => $sender->uuid])
        ->assertStatus(202);

    Mail::assertSent(TransactionalMail::class, fn (TransactionalMail $mail): bool => $mail->mailer === $sender->mailerName());
});

test('the attachments are sent with the email and deleted afterwards', function () {
    Mail::fake();
    [, $plainText] = transactionalToken();

    $this->withToken($plainText)->postJson(route('api.v1.tx.store'), [
        'template' => passwordReminderTemplate()->uuid,
        'to' => 'anna@example.com',
        'attachments' => [['filename' => 'invoice-1042.pdf', 'content' => chunk_split(base64_encode('%PDF-1.4 invoice')), 'content_type' => 'application/pdf']],
    ])->assertStatus(202);

    Mail::assertSent(TransactionalMail::class, function (TransactionalMail $mail): bool {
        $attachment = $mail->attachments()[0];

        return $attachment->as === 'invoice-1042.pdf' && $attachment->mime === 'application/pdf';
    });

    expect(TransactionalMessage::sole()->attachments)->toBeNull()
        ->and(Storage::disk(TransactionalMessage::ATTACHMENT_DISK)->allFiles())->toBe([]);
});

test('the call is validated', function (Closure $payload, string $field) {
    Queue::fake();
    BlockedAddress::query()->create(['value' => 'blocked.example']);
    [, $plainText] = transactionalToken();

    $this->withToken($plainText)->postJson(route('api.v1.tx.store'), $payload(passwordReminderTemplate()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(TransactionalMessage::query()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'an unknown template' => [fn (EmailTemplate $template) => ['template' => (string) Str::uuid(), 'to' => 'anna@example.com'], 'template'],
    'a bad address' => [fn (EmailTemplate $template) => ['template' => $template->uuid, 'to' => 'not an email'], 'to'],
    'a blocked address' => [fn (EmailTemplate $template) => ['template' => $template->uuid, 'to' => 'anna@blocked.example'], 'to'],
    'no subject anywhere' => [fn (EmailTemplate $template) => ['template' => tap($template)->update(['subject' => null])->uuid, 'to' => 'anna@example.com'], 'subject'],
    'a template without content' => [fn (EmailTemplate $template) => ['template' => tap($template)->update(['body' => ' '])->uuid, 'to' => 'anna@example.com'], 'template'],
    'a data key that is no tag' => [fn (EmailTemplate $template) => ['template' => $template->uuid, 'to' => 'anna@example.com', 'data' => ['first name' => 'Anna']], 'data'],
    'an attachment that is not base64' => [fn (EmailTemplate $template) => ['template' => $template->uuid, 'to' => 'anna@example.com', 'attachments' => [['filename' => 'a.txt', 'content' => '*not base64*']]], 'attachments.0.content'],
    'an attachment name with a path' => [fn (EmailTemplate $template) => ['template' => $template->uuid, 'to' => 'anna@example.com', 'attachments' => [['filename' => '../a.txt', 'content' => base64_encode('a')]]], 'attachments.0.filename'],
    'an inactive sender' => [fn (EmailTemplate $template) => ['template' => $template->uuid, 'to' => 'anna@example.com', 'sender' => Sender::factory()->inactive()->create()->uuid], 'sender'],
]);

test('a failed sending keeps the error and forgets the data', function () {
    $message = TransactionalMessage::factory()->create(['data' => ['reset_url' => 'https://shop.example/reset']]);

    (new SendTransactionalMessage($message))->failed(new RuntimeException('Connection refused'));

    expect($message->fresh())->status->toBe(TransactionalMessageStatus::Failed)->error->toBe('Connection refused')->data->toBeNull();
});

test('a sent email is not sent again', function () {
    Mail::fake();
    $message = TransactionalMessage::factory()->sent()->create();

    (new SendTransactionalMessage($message))->handle();

    Mail::assertNothingSent();
});

test('an email can be looked up only with the token that sent it', function () {
    [$token, $plainText] = transactionalToken();
    [, $otherPlainText] = transactionalToken();
    $message = TransactionalMessage::factory()->sent()->create(['api_token_id' => $token->id]);

    $this->withToken($plainText)->getJson(route('api.v1.tx.show', $message))
        ->assertOk()
        ->assertJsonPath('data.status', 'sent')
        ->assertJsonMissingPath('data.data');

    $this->withToken($otherPlainText)->getJson(route('api.v1.tx.show', $message))->assertNotFound();
});

test('the finished emails are deleted after the retention, those waiting are kept', function () {
    $old = TransactionalMessage::factory()->sent()->create(['created_at' => now()->subDays(31)]);
    $waiting = TransactionalMessage::factory()->create(['created_at' => now()->subDays(31)]);
    $recent = TransactionalMessage::factory()->sent()->create();

    $this->artisan('mailbat:prune')->assertSuccessful();

    expect(TransactionalMessage::query()->pluck('id')->all())->toEqualCanonicalizing([$waiting->id, $recent->id])
        ->and($old->fresh())->toBeNull();
});

test('the sent message carries the attachment and no unsubscribe header', function () {
    [, $plainText] = transactionalToken();

    $this->withToken($plainText)->postJson(route('api.v1.tx.store'), [
        'template' => passwordReminderTemplate()->uuid,
        'to' => 'anna@example.com',
        'attachments' => [['filename' => 'invoice.txt', 'content' => base64_encode('Invoice 1042')]],
    ])->assertStatus(202);

    $sent = app('mailer')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();

    expect($sent->getAttachments())->toHaveCount(1)
        ->and($sent->getAttachments()[0]->getFilename())->toBe('invoice.txt')
        ->and($sent->getAttachments()[0]->getBody())->toBe('Invoice 1042')
        ->and($sent->getHeaders()->has('List-Unsubscribe'))->toBeFalse();
});
