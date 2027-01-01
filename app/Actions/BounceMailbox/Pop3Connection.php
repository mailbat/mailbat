<?php

namespace App\Actions\BounceMailbox;

use RuntimeException;

/**
 * A POP3 mailbox (RFC 1939), spoken to directly over the socket. The messages are told apart between sessions by
 * their UIDL; the deleted ones are removed when the session ends with QUIT.
 */
class Pop3Connection implements MailboxConnection
{
    public function __construct(private MailboxSocket $socket) {}

    public function open(string $host, int $port, string $encryption, string $username, string $password): void
    {
        $this->socket->open($host, $port, $encryption);
        $this->expectOk($this->socket->readLine(), 'greeting');

        if ($encryption === 'tls') {
            $this->command('STLS');
            $this->socket->startTls();
        }

        if (preg_match('/[\r\n]/', $username.$password) === 1) {
            throw new RuntimeException('The POP3 username and password cannot contain line breaks.');
        }

        $this->command('USER '.$username, name: 'USER');
        $this->command('PASS '.$password, name: 'PASS');
    }

    public function messages(): array
    {
        $this->command('UIDL');
        $messages = [];

        foreach ($this->multiline() as $line) {
            if (preg_match('/^(\d+)\s+(\S+)/', $line, $match) === 1) {
                $messages[(int) $match[1]] = $match[2];
            }
        }

        return $messages;
    }

    public function fetch(int $number): string
    {
        $this->command("RETR {$number}");

        return implode("\r\n", $this->multiline())."\r\n";
    }

    public function delete(int $number): void
    {
        $this->command("DELE {$number}");
    }

    public function close(): void
    {
        try {
            $this->command('QUIT');
        } finally {
            $this->socket->close();
        }
    }

    private function command(string $command, ?string $name = null): string
    {
        $this->socket->writeLine($command);

        return $this->expectOk($this->socket->readLine(), $name ?? $command);
    }

    private function expectOk(string $line, string $name): string
    {
        if (! str_starts_with($line, '+OK')) {
            throw new RuntimeException("The POP3 server refused {$name}: {$line}");
        }

        return $line;
    }

    /**
     * The lines of a multi-line answer, up to the closing dot, with the dot-stuffing undone.
     *
     * @return list<string>
     */
    private function multiline(): array
    {
        $lines = [];

        while (($line = $this->socket->readLine()) !== '.') {
            $lines[] = str_starts_with($line, '..') ? substr($line, 1) : $line;
        }

        return $lines;
    }
}
