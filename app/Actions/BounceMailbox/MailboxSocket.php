<?php

namespace App\Actions\BounceMailbox;

use RuntimeException;

/**
 * The line-based connection to a mail server that the IMAP and POP3 clients talk over: implicit TLS ("ssl"), a plain
 * connection upgraded with STARTTLS ("tls"), or a plain one ("none"). Certificates are verified.
 */
class MailboxSocket
{
    public const int TIMEOUT_SECONDS = 20;

    /**
     * @var resource|null
     */
    private $stream = null;

    public function open(string $host, int $port, string $encryption): void
    {
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
        $address = ($encryption === 'ssl' ? 'tls://' : 'tcp://').$host.':'.$port;
        $stream = @stream_socket_client($address, $errorCode, $errorMessage, self::TIMEOUT_SECONDS, STREAM_CLIENT_CONNECT, $context);

        if ($stream === false) {
            throw new RuntimeException("Could not connect to {$host}:{$port}: {$errorMessage}");
        }

        stream_set_timeout($stream, self::TIMEOUT_SECONDS);
        $this->stream = $stream;
    }

    /**
     * Switch the open connection to TLS, after the server agreed to STARTTLS (IMAP) or STLS (POP3).
     */
    public function startTls(): void
    {
        if (@stream_socket_enable_crypto($this->stream(), true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
            throw new RuntimeException('Could not start TLS with the mail server.');
        }
    }

    /**
     * The next line the server sent, without its line ending.
     */
    public function readLine(): string
    {
        $line = fgets($this->stream());

        if ($line === false) {
            throw new RuntimeException('The mail server closed the connection or did not answer in time.');
        }

        return rtrim($line, "\r\n");
    }

    /**
     * The next bytes the server sent, e.g. an IMAP literal.
     */
    public function read(int $length): string
    {
        $data = '';

        while (($remaining = $length - strlen($data)) > 0) {
            $chunk = fread($this->stream(), $remaining);

            if ($chunk === false || ($chunk === '' && feof($this->stream()))) {
                throw new RuntimeException('The mail server closed the connection.');
            }

            $data .= $chunk;
        }

        return $data;
    }

    public function writeLine(string $line): void
    {
        if (@fwrite($this->stream(), $line."\r\n") === false) {
            throw new RuntimeException('Could not write to the mail server.');
        }
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }

        $this->stream = null;
    }

    /**
     * @return resource
     */
    private function stream()
    {
        if (! is_resource($this->stream)) {
            throw new RuntimeException('The connection to the mail server is not open.');
        }

        return $this->stream;
    }
}
