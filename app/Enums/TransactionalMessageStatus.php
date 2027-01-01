<?php

namespace App\Enums;

/**
 * Where a transactional email sent through the API is (see SendTransactionalMessage).
 */
enum TransactionalMessageStatus: string
{
    /**
     * Accepted, waiting in the queue to be sent.
     */
    case Queued = 'queued';

    /**
     * The mail server took it.
     */
    case Sent = 'sent';

    /**
     * Every attempt failed; the error is kept.
     */
    case Failed = 'failed';
}
