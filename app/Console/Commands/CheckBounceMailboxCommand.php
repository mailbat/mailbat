<?php

namespace App\Console\Commands;

use App\Actions\BounceMailbox\CheckBounceMailbox;
use App\Actions\BounceMailbox\OpenBounceMailbox;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Runs every five minutes while a bounce mailbox is set up: records the bounces and complaints that arrived in it.
 */
#[Signature('mailbat:check-bounces')]
#[Description('Read the bounce mailbox and record its bounces and spam complaints')]
class CheckBounceMailboxCommand extends Command
{
    public function handle(CheckBounceMailbox $checkBounceMailbox): int
    {
        if (! OpenBounceMailbox::isConfigured()) {
            $this->components->warn('No bounce mailbox is set up (System settings → Bounces).');

            return self::SUCCESS;
        }

        $result = $checkBounceMailbox();

        if (! is_null($result['error'])) {
            $this->components->error($result['error']);

            return self::FAILURE;
        }

        $this->components->info("{$result['messages']} messages read, {$result['bounces']} bounces and complaints recorded.");

        return self::SUCCESS;
    }
}
