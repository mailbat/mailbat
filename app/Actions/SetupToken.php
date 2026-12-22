<?php

namespace App\Actions;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The secret that opens the first-run setup wizard, so a freshly installed instance that is already reachable from the
 * internet cannot be taken over by whoever finds it first. It is kept in a file of the private storage, readable only
 * on the server: `php artisan mailbat:setup-url` prints the wizard's address with it (the installer and the Docker
 * container do so on their own). Opening that address unlocks the wizard for the browser's session.
 */
class SetupToken
{
    public const string FILE = 'setup-token';

    public const string SESSION_KEY = 'setup.unlocked';

    private const string DISK = 'local';

    /**
     * The token, created on the first call.
     */
    public function current(): string
    {
        $token = $this->stored();

        if (is_null($token)) {
            $token = $this->regenerate();
        }

        return $token;
    }

    /**
     * Replace the token with a new one: the addresses printed before stop working.
     */
    public function regenerate(): string
    {
        $token = Str::random(40);

        Storage::disk(self::DISK)->put(self::FILE, $token);

        return $token;
    }

    public function matches(string $given): bool
    {
        $token = $this->stored();

        return ! is_null($token) && hash_equals($token, $given);
    }

    /**
     * Let the current browser session use the wizard.
     */
    public function unlock(): void
    {
        session()->put(self::SESSION_KEY, true);
    }

    public function isUnlocked(): bool
    {
        return session()->get(self::SESSION_KEY) === true;
    }

    /**
     * Delete the token once the setup is completed: it is never needed again.
     */
    public function forget(): void
    {
        Storage::disk(self::DISK)->delete(self::FILE);
        session()->forget(self::SESSION_KEY);
    }

    private function stored(): ?string
    {
        $token = trim((string) Storage::disk(self::DISK)->get(self::FILE));

        return $token === '' ? null : $token;
    }
}
