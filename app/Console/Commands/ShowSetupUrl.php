<?php

namespace App\Console\Commands;

use App\Actions\CheckSetupStatus;
use App\Actions\SetupToken;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Prints the address that opens the first-run setup wizard, with the setup token in it (see SetupToken). The installer
 * and the Docker container run it on their own, so the address is in their output.
 */
#[Signature('mailbat:setup-url {--regenerate : Replace the token, so the addresses printed before stop working}')]
#[Description('Print the address of the first-run setup wizard')]
class ShowSetupUrl extends Command
{
    public function handle(CheckSetupStatus $checkSetupStatus, SetupToken $setupToken): int
    {
        if ($checkSetupStatus()) {
            $this->components->info('The setup is already completed. Sign in at '.route('login'));

            return self::SUCCESS;
        }

        $token = $this->option('regenerate') ? $setupToken->regenerate() : $setupToken->current();

        $this->components->info('Open this address to set up Mailbat and create the first admin account:');
        $this->line('  '.route('setup', ['token' => $token]));
        $this->newLine();

        return self::SUCCESS;
    }
}
