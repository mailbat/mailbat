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
 *
 * It fails when the key files are there but cannot be used: one of them is missing, or the user running it cannot
 * read them (typically because they were created by root). The sign-in of the AI apps fails with an error 500 then.
 */
#[Signature('mailbat:oauth-keys')]
#[Description('Create the OAuth keys of the MCP server, if there are none yet')]
class CreateOAuthKeys extends Command
{
    public function handle(): int
    {
        if (filled(config('passport.private_key'))) {
            $this->components->info('The OAuth keys are set in the environment.');

            return self::SUCCESS;
        }

        $keyFiles = [Passport::keyPath('oauth-private.key'), Passport::keyPath('oauth-public.key')];
        $existingKeyFiles = array_values(array_filter($keyFiles, file_exists(...)));

        if ($existingKeyFiles === []) {
            return $this->call('passport:keys');
        }

        if (count($existingKeyFiles) < count($keyFiles)) {
            $this->components->error('Only one of the OAuth keys exists: '.implode(', ', $existingKeyFiles).'.');
            $this->line('  Restore the other one, or create both again with <comment>php artisan passport:keys --force</comment> (the connected AI apps then have to be connected again).');

            return self::FAILURE;
        }

        $unreadableKeyFiles = array_values(array_filter($keyFiles, fn (string $keyFile): bool => ! is_readable($keyFile)));

        if ($unreadableKeyFiles !== []) {
            $currentUser = function_exists('posix_geteuid') ? $this->userName(posix_geteuid()) : (get_current_user() ?: 'The current user');

            foreach ($unreadableKeyFiles as $keyFile) {
                $this->components->error("{$currentUser} cannot read {$keyFile}, which belongs to {$this->userName((int) fileowner($keyFile))}.");
            }

            $files = implode(' ', $unreadableKeyFiles);
            $this->line("  Give them to the user PHP runs as and let only that user read them, e.g. <comment>sudo chown {$currentUser}: {$files} && sudo chmod 600 {$files}</comment>, and run this command as that user.");

            return self::FAILURE;
        }

        $this->components->info('The OAuth keys already exist.');

        return self::SUCCESS;
    }

    /**
     * The name of the system user, or its id when it has no name.
     */
    private function userName(int $userId): string
    {
        $user = function_exists('posix_getpwuid') ? posix_getpwuid($userId) : false;

        return is_array($user) ? $user['name'] : (string) $userId;
    }
}
