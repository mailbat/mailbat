<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Laravel\Passport\Passport;

/**
 * Creates the keys the OAuth server signs the access tokens of the AI apps with (see the MCP server), once: the
 * installers and the Docker container run it on every install, update and start, so it leaves existing keys alone.
 * Keys given in the environment (PASSPORT_PRIVATE_KEY, PASSPORT_PUBLIC_KEY) are used instead of files.
 */
#[Signature('mailbat:oauth-keys')]
#[Description('Create the OAuth keys of the MCP server, if there are none yet')]
class CreateOAuthKeys extends Command
{
    public function handle(): int
    {
        if (filled(config('passport.private_key')) || file_exists(Passport::keyPath('oauth-private.key'))) {
            $this->components->info('The OAuth keys already exist.');

            return self::SUCCESS;
        }

        return $this->call('passport:keys');
    }
}
