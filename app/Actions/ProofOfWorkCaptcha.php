<?php

namespace App\Actions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A captcha that asks the visitor's browser for some work instead of asking the visitor anything: it runs on the
 * server and in the browser only, with no outside service and no cookie, in the manner of ALTCHA.
 *
 * The challenge is the SHA-256 hash of a random salt followed by a secret number up to MAX_NUMBER; the browser finds
 * the number by trying them all (public/captcha.js), which takes a moment for one visitor and adds up for a bot
 * sending thousands of forms. The challenge is signed with an HMAC of the application key, so the server keeps
 * nothing until it is solved; the salt carries its expiry, and a solved challenge is remembered until then, so it
 * counts once.
 */
class ProofOfWorkCaptcha
{
    /**
     * The name of the form field that carries the solution.
     */
    public const string FIELD = 'mailbat_captcha';

    /**
     * The largest secret number. A browser tries about half of them on average, well under a second on a phone.
     */
    public const int MAX_NUMBER = 200_000;

    /**
     * How long a challenge can be solved and sent in.
     */
    public const int EXPIRES_IN_MINUTES = 60;

    private const string ALGORITHM = 'SHA-256';

    /**
     * A new challenge for the browser: the algorithm, the hash to find, the salt, the largest number and the signature.
     *
     * @return array{algorithm: string, challenge: string, salt: string, maxnumber: int, signature: string}
     */
    public function challenge(): array
    {
        $salt = Str::random(24).'?expires='.now()->addMinutes(self::EXPIRES_IN_MINUTES)->getTimestamp();
        $challenge = hash('sha256', $salt.random_int(0, self::MAX_NUMBER));

        return [
            'algorithm' => self::ALGORITHM,
            'challenge' => $challenge,
            'salt' => $salt,
            'maxnumber' => self::MAX_NUMBER,
            'signature' => $this->signatureOf($challenge),
        ];
    }

    /**
     * Whether the solution the form sent (base64-encoded JSON of the challenge with the number found) is right, signed
     * by this application, not expired and not used before. A right one is used up by the check.
     */
    public function verify(mixed $solution): bool
    {
        $payload = is_string($solution) ? json_decode((string) base64_decode($solution, true), true) : null;

        if (! is_array($payload)) {
            return false;
        }

        $algorithm = $payload['algorithm'] ?? null;
        $challenge = $payload['challenge'] ?? null;
        $salt = $payload['salt'] ?? null;
        $number = $payload['number'] ?? null;
        $signature = $payload['signature'] ?? null;

        if ($algorithm !== self::ALGORITHM || ! is_string($challenge) || ! is_string($salt) || ! is_int($number) || ! is_string($signature)) {
            return false;
        }

        $expiresAt = $this->expiryOf($salt);

        if (is_null($expiresAt) || $expiresAt < now()->getTimestamp()) {
            return false;
        }

        if (! hash_equals($this->signatureOf($challenge), $signature) || ! hash_equals($challenge, hash('sha256', $salt.$number))) {
            return false;
        }

        return Cache::add('captcha-solved:'.$challenge, true, now()->setTimestamp($expiresAt));
    }

    /**
     * The expiry the salt carries, as a Unix timestamp.
     */
    private function expiryOf(string $salt): ?int
    {
        parse_str(Str::after($salt, '?'), $parameters);
        $expires = $parameters['expires'] ?? null;

        return is_string($expires) && ctype_digit($expires) ? (int) $expires : null;
    }

    private function signatureOf(string $challenge): string
    {
        return hash_hmac('sha256', $challenge, 'proof-of-work-captcha'.config('app.key'));
    }
}
