<?php

namespace App\Actions\BounceMailbox;

/**
 * An open connection to the bounce mailbox: its messages can be listed, read and deleted.
 */
interface MailboxConnection
{
    /**
     * The messages in the mailbox: their number in this session => their unique id, which stays the same between
     * sessions.
     *
     * @return array<int, string>
     */
    public function messages(): array;

    /**
     * The whole raw message (headers and body), without marking it read.
     */
    public function fetch(int $number): string;

    /**
     * Mark the message for deletion; it is deleted when the connection is closed.
     */
    public function delete(int $number): void;

    /**
     * Apply the deletions and log out.
     */
    public function close(): void;
}
