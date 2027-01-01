<?php

namespace App\Actions\BounceMailbox;

use RuntimeException;

/**
 * The INBOX of an IMAP mailbox (RFC 9051), spoken to directly over the socket, so the PHP imap extension (no longer
 * part of PHP) is not needed. Only the few commands the bounce processing uses are implemented. Reading a message
 * does not mark it read (BODY.PEEK); the deleted ones are expunged on close.
 */
class ImapConnection implements MailboxConnection
{
    private int $tagNumber = 0;

    private int $messageCount = 0;

    public function __construct(private MailboxSocket $socket) {}

    public function open(string $host, int $port, string $encryption, string $username, string $password): void
    {
        $this->socket->open($host, $port, $encryption);

        $greeting = $this->socket->readLine();

        if (! str_starts_with($greeting, '* OK') && ! str_starts_with($greeting, '* PREAUTH')) {
            throw new RuntimeException('Unexpected IMAP greeting: '.$greeting);
        }

        if ($encryption === 'tls') {
            $this->command('STARTTLS');
            $this->socket->startTls();
        }

        if (str_starts_with($greeting, '* OK')) {
            $this->command('LOGIN '.$this->quoted($username).' '.$this->quoted($password), hidden: true);
        }

        foreach ($this->command('SELECT INBOX')['lines'] as $line) {
            if (preg_match('/^\* (\d+) EXISTS/i', $line, $match) === 1) {
                $this->messageCount = (int) $match[1];
            }
        }
    }

    public function messages(): array
    {
        if ($this->messageCount === 0) {
            return [];
        }

        $messages = [];

        foreach ($this->command('FETCH 1:* (UID)')['lines'] as $line) {
            if (preg_match('/^\* (\d+) FETCH \(.*UID (\d+)/i', $line, $match) === 1) {
                $messages[(int) $match[1]] = $match[2];
            }
        }

        ksort($messages);

        return $messages;
    }

    public function fetch(int $number): string
    {
        $literals = $this->command("FETCH {$number} BODY.PEEK[]")['literals'];

        if ($literals === []) {
            throw new RuntimeException("The IMAP server did not send message {$number}.");
        }

        return $literals[0];
    }

    public function delete(int $number): void
    {
        $this->command("STORE {$number} +FLAGS.SILENT (\\Deleted)");
    }

    public function close(): void
    {
        try {
            $this->command('EXPUNGE');
            $this->command('LOGOUT');
        } finally {
            $this->socket->close();
        }
    }

    /**
     * Send a command and read the answer up to its tagged status line, which has to be OK.
     *
     * @param  bool  $hidden  Whether the command carries a secret, left out of the error message.
     * @return array{lines: list<string>, literals: list<string>}
     */
    private function command(string $command, bool $hidden = false): array
    {
        $tag = 'A'.(++$this->tagNumber);
        $this->socket->writeLine($tag.' '.$command);

        $lines = [];
        $literals = [];

        while (true) {
            $line = $this->socket->readLine();

            if (preg_match('/\{(\d+)\}$/', $line, $match) === 1) {
                $literals[] = $this->socket->read((int) $match[1]);
            }

            if (str_starts_with($line, $tag.' ')) {
                $status = substr($line, strlen($tag) + 1);

                if (! str_starts_with(strtoupper($status), 'OK')) {
                    $name = $hidden ? strtok($command, ' ') : $command;

                    throw new RuntimeException("The IMAP server refused {$name}: {$status}");
                }

                return ['lines' => $lines, 'literals' => $literals];
            }

            $lines[] = $line;
        }
    }

    /**
     * An IMAP quoted string.
     */
    private function quoted(string $value): string
    {
        if (preg_match('/[\r\n]/', $value) === 1) {
            throw new RuntimeException('The IMAP username and password cannot contain line breaks.');
        }

        return '"'.addcslashes($value, '"\\').'"';
    }
}
