<?php

use App\Actions\BounceMailbox\BounceMessage;
use App\Actions\BounceMailbox\CheckBounceMailbox;
use App\Actions\BounceMailbox\ImapConnection;
use App\Actions\BounceMailbox\MailboxConnection;
use App\Actions\BounceMailbox\MailboxSocket;
use App\Actions\BounceMailbox\OpenBounceMailbox;
use App\Actions\BounceMailbox\Pop3Connection;
use App\Enums\BounceProvider;
use App\Enums\BounceType;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Models\BounceEvent;
use App\Models\Setting;
use App\Models\Subscriber;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * A delivery status notification (RFC 3464) about one recipient.
 */
function deliveryStatusNotification(string $recipient, string $action, string $status, string $messageId = 'dsn-1@mx.example.net'): string
{
    return <<<MAIL
        From: Mail Delivery System <MAILER-DAEMON@mx.example.net>
        To: bounces@example.com
        Subject: Undelivered Mail Returned to Sender
        Message-ID: <{$messageId}>
        Date: Fri, 01 Jan 2027 10:00:00 +0000
        MIME-Version: 1.0
        Content-Type: multipart/report; report-type=delivery-status; boundary="BOUNDARY"

        --BOUNDARY
        Content-Type: text/plain

        This is the mail system at host mx.example.net. Your message could not be delivered.

        --BOUNDARY
        Content-Type: message/delivery-status

        Reporting-MTA: dns; mx.example.net

        Final-Recipient: rfc822; {$recipient}
        Original-Recipient: rfc822;{$recipient}
        Action: {$action}
        Status: {$status}
        Diagnostic-Code: smtp; 550 {$status} Recipient address rejected

        --BOUNDARY
        Content-Type: text/rfc822-headers

        From: news@example.com
        To: {$recipient}
        Subject: Our newsletter

        --BOUNDARY--
        MAIL;
}

/**
 * A spam complaint in the Abuse Reporting Format (RFC 5965).
 */
function abuseReport(string $feedbackFields, string $originalTo): string
{
    return <<<MAIL
        From: feedbackloop@mail.example.org
        To: bounces@example.com
        Subject: Abuse report
        Message-ID: <arf-1@mail.example.org>
        MIME-Version: 1.0
        Content-Type: multipart/report; report-type=feedback-report; boundary="ARF"

        --ARF
        Content-Type: text/plain

        This is an email abuse report.

        --ARF
        Content-Type: message/feedback-report

        Feedback-Type: abuse
        User-Agent: SomeFBL/1.0
        Version: 1
        {$feedbackFields}

        --ARF
        Content-Type: message/rfc822

        From: news@example.com
        To: {$originalTo}
        Subject: Our newsletter

        Hello!

        --ARF--
        MAIL;
}

test('the bounce messages report the recipient and the type', function (string $raw, array $expected) {
    $notifications = array_map(fn (array $notification): array => [$notification['email'], $notification['type']], BounceMessage::notificationsIn($raw));

    expect($notifications)->toBe($expected);
})->with([
    'permanent failure' => fn () => [deliveryStatusNotification('Anna@Example.com', 'failed', '5.1.1'), [['anna@example.com', BounceType::Hard]]],
    'temporary failure' => fn () => [deliveryStatusNotification('anna@example.com', 'failed', '4.4.7'), [['anna@example.com', BounceType::Soft]]],
    'full mailbox' => fn () => [deliveryStatusNotification('anna@example.com', 'failed', '5.2.2'), [['anna@example.com', BounceType::Soft]]],
    'delay warning' => fn () => [deliveryStatusNotification('anna@example.com', 'delayed', '4.4.1'), []],
    'complaint with the recipient field' => fn () => [abuseReport('Original-Rcpt-To: anna@example.com', 'redacted'), [['anna@example.com', BounceType::Complaint]]],
    'complaint with the attached message' => fn () => [abuseReport('Source-IP: 192.0.2.1', 'Anna <anna@example.com>'), [['anna@example.com', BounceType::Complaint]]],
    'exim bounce' => fn () => ["From: Mail Delivery System <Mailer-Daemon@mx.example.net>\nSubject: Mail delivery failed: returning message to sender\nX-Failed-Recipients: anna@example.com\n\nThis message was created automatically by mail delivery software.\n\n  anna@example.com\n    host mx.example.com said: 550 5.1.1 No such user\n", [['anna@example.com', BounceType::Hard]]],
    'qmail failure notice' => fn () => ["From: MAILER-DAEMON@mx.example.net\nSubject: failure notice\n\nHi. This is the qmail-send program.\n\n<anna@example.com>:\n452 mailbox temporarily unavailable\n", [['anna@example.com', BounceType::Soft]]],
    'a reply' => fn () => ["From: Anna <anna@example.com>\nSubject: Re: Our newsletter\n\nThanks, 550 of them!\n", []],
]);

test('a base64 encoded delivery status is read too', function () {
    $raw = "From: MAILER-DAEMON@mx.example.net\nMessage-ID: <b64@mx>\nContent-Type: multipart/report; report-type=delivery-status; boundary=XYZ\n\n--XYZ\nContent-Type: message/delivery-status\nContent-Transfer-Encoding: base64\n\n"
        .chunk_split(base64_encode("Reporting-MTA: dns; mx\n\nFinal-Recipient: rfc822; anna@example.com\nAction: failed\nStatus: 5.1.1\n"))
        ."\n--XYZ--\n";

    expect(BounceMessage::notificationsIn($raw))->sequence(
        fn ($notification) => $notification->email->toBe('anna@example.com')->type->toBe(BounceType::Hard)->event_id->toBe('b64@mx:anna@example.com'),
    );
});

/**
 * Stand in for the mailbox with the given messages, by unique id.
 *
 * @param  array<string, string>  $messages
 */
function fakeBounceMailbox(array $messages): MailboxConnection
{
    $connection = new class($messages) implements MailboxConnection
    {
        /** @var list<string> */
        public array $fetched = [];

        /** @var list<string> */
        public array $deleted = [];

        /** @var list<string> */
        private array $uids;

        /**
         * @param  array<string, string>  $messagesByUid
         */
        public function __construct(private array $messagesByUid)
        {
            $this->uids = array_keys($messagesByUid);
        }

        public function messages(): array
        {
            return array_combine(range(1, count($this->uids)), $this->uids) ?: [];
        }

        public function fetch(int $number): string
        {
            $this->fetched[] = $this->uids[$number - 1];

            return $this->messagesByUid[$this->uids[$number - 1]];
        }

        public function delete(int $number): void
        {
            $this->deleted[] = $this->uids[$number - 1];
        }

        public function close(): void {}
    };

    app()->instance(OpenBounceMailbox::class, new class($connection) extends OpenBounceMailbox
    {
        public function __construct(private MailboxConnection $connection) {}

        public function __invoke(): MailboxConnection
        {
            return $this->connection;
        }
    });

    return $connection;
}

test('the check records the bounces, deletes their messages and leaves the others, reading them once', function () {
    $anna = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $connection = fakeBounceMailbox([
        'uid-1' => deliveryStatusNotification('anna@example.com', 'failed', '5.1.1'),
        'uid-2' => "From: someone@example.org\nSubject: Hello\n\nJust saying hi.\n",
    ]);

    $result = app(CheckBounceMailbox::class)();
    app(CheckBounceMailbox::class)();

    expect($result)->messages->toBe(2)->bounces->toBe(1)->error->toBeNull()
        ->and($connection->deleted)->toBe(['uid-1', 'uid-1'])
        ->and($connection->fetched)->toBe(['uid-1', 'uid-2', 'uid-1'])
        ->and($anna->fresh()->status)->toBe(SubscriberStatus::Bounced)
        ->and(BounceEvent::sole())->provider->toBe(BounceProvider::Mailbox)->subscriber_id->toBe($anna->id);
});

test('a failed check is remembered with its error for the settings page', function () {
    app()->instance(OpenBounceMailbox::class, new class extends OpenBounceMailbox
    {
        public function __invoke(): MailboxConnection
        {
            throw new RuntimeException('The IMAP server refused LOGIN: NO [AUTHENTICATIONFAILED]');
        }
    });
    $this->actingAs(userWithPermissions(Permission::SettingsView, Permission::SettingsUpdate));
    Setting::setValue('bounces.mailbox_protocol', 'imap');
    Setting::setValue('bounces.mailbox_host', 'imap.example.com');
    Setting::setValue('bounces.mailbox_username', 'bounces@example.com');

    Livewire::test('pages::system-settings.index-page', ['group' => 'bounces'])
        ->call('checkBounceMailbox')
        ->assertSee('NO [AUTHENTICATIONFAILED]');

    expect(CheckBounceMailbox::lastCheck()['error'])->toContain('AUTHENTICATIONFAILED');
});

test('the check command does nothing while no mailbox is set up', function () {
    $this->artisan('mailbat:check-bounces')->assertSuccessful();

    expect(CheckBounceMailbox::lastCheck())->toBeNull();
});

/**
 * A socket that answers with the given lines and records what was written to it.
 *
 * @param  list<string>  $answers
 */
function scriptedMailServer(array $answers): MailboxSocket
{
    return new class($answers) extends MailboxSocket
    {
        /** @var list<string> */
        public array $written = [];

        private string $buffer;

        /**
         * @param  list<string>  $answers
         */
        public function __construct(array $answers)
        {
            $this->buffer = implode("\r\n", $answers)."\r\n";
        }

        public function open(string $host, int $port, string $encryption): void {}

        public function startTls(): void
        {
            $this->written[] = '(tls)';
        }

        public function readLine(): string
        {
            $position = strpos($this->buffer, "\r\n");
            $line = substr($this->buffer, 0, (int) $position);
            $this->buffer = substr($this->buffer, (int) $position + 2);

            return $line;
        }

        public function read(int $length): string
        {
            $data = substr($this->buffer, 0, $length);
            $this->buffer = substr($this->buffer, $length);

            return $data;
        }

        public function writeLine(string $line): void
        {
            $this->written[] = $line;
        }

        public function close(): void {}
    };
}

test('the imap client lists, reads and deletes the messages of the inbox', function () {
    $message = "Subject: Hi\r\n\r\nBody";
    $socket = scriptedMailServer([
        '* OK IMAP ready',
        'A1 OK STARTTLS done',
        'A2 OK LOGIN done',
        '* 2 EXISTS', 'A3 OK [READ-WRITE] SELECT done',
        '* 1 FETCH (UID 41)', '* 2 FETCH (UID 42)', 'A4 OK FETCH done',
        '* 2 FETCH (BODY[] {'.strlen($message).'}', $message.')', 'A5 OK FETCH done',
        'A6 OK STORE done',
        'A7 OK EXPUNGE done',
        '* BYE', 'A8 OK LOGOUT done',
    ]);
    $imap = new ImapConnection($socket);

    $imap->open('imap.example.com', 143, 'tls', 'bounces@example.com', 'pa"ss');

    expect($imap->messages())->toBe([1 => '41', 2 => '42'])
        ->and($imap->fetch(2))->toBe($message);
    $imap->delete(2);
    $imap->close();

    expect($socket->written)->toBe([
        'A1 STARTTLS', '(tls)', 'A2 LOGIN "bounces@example.com" "pa\"ss"', 'A3 SELECT INBOX', 'A4 FETCH 1:* (UID)',
        'A5 FETCH 2 BODY.PEEK[]', 'A6 STORE 2 +FLAGS.SILENT (\Deleted)', 'A7 EXPUNGE', 'A8 LOGOUT',
    ]);
});

test('a refused imap login is an error that does not show the password', function () {
    $imap = new ImapConnection(scriptedMailServer(['* OK IMAP ready', 'A1 NO [AUTHENTICATIONFAILED] Invalid credentials']));

    expect(fn () => $imap->open('imap.example.com', 993, 'ssl', 'bounces@example.com', 'secret'))
        ->toThrow(RuntimeException::class, 'The IMAP server refused LOGIN: NO [AUTHENTICATIONFAILED] Invalid credentials');
});

test('the pop3 client lists, reads and deletes the messages', function () {
    $socket = scriptedMailServer([
        '+OK POP3 ready',
        '+OK', '+OK logged in',
        '+OK', '1 uid-a', '2 uid-b', '.',
        '+OK message follows', 'Subject: Hi', '', '..dotted line', '.',
        '+OK deleted',
        '+OK bye',
    ]);
    $pop3 = new Pop3Connection($socket);

    $pop3->open('pop.example.com', 995, 'ssl', 'bounces@example.com', 'secret');

    expect($pop3->messages())->toBe([1 => 'uid-a', 2 => 'uid-b'])
        ->and($pop3->fetch(1))->toBe("Subject: Hi\r\n\r\n.dotted line\r\n");
    $pop3->delete(1);
    $pop3->close();

    expect($socket->written)->toBe(['USER bounces@example.com', 'PASS secret', 'UIDL', 'RETR 1', 'DELE 1', 'QUIT']);
});

test('the return path setting becomes the envelope sender of the emails', function () {
    Setting::setValue('bounces.return_path', 'bounces@example.com');
    app()->forgetInstance('mail.manager');
    app()->forgetInstance('mailer');
    Mail::clearResolvedInstances();

    Mail::mailer('array')->raw('Hello', fn ($message) => $message->to('anna@example.com')->subject('Hi'));

    $sent = app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages()->sole();

    expect($sent->getEnvelope()->getSender()->getAddress())->toBe('bounces@example.com');
});
