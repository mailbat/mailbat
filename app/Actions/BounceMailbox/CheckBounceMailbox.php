<?php

namespace App\Actions\BounceMailbox;

use App\Enums\BounceProvider;
use App\Models\BounceEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads the bounce mailbox (run every five minutes by mailbat:check-bounces): the bounces and spam complaints of its
 * messages are recorded like those of the webhooks (see BounceMessage and BounceEvent::record()), and the messages
 * are deleted. Any other message is left in the mailbox, and remembered so it is not read again.
 *
 * The outcome of the last check is kept for the Bounces tab of the system settings.
 *
 * @phpstan-type CheckResult array{checked_at: string, messages: int, bounces: int, error: string|null}
 */
class CheckBounceMailbox
{
    /**
     * The most messages one check reads; the rest wait for the next one.
     */
    public const int MAX_MESSAGES = 200;

    /**
     * How long a message that is not a bounce is remembered.
     */
    public const int REMEMBER_DAYS = 30;

    public const string LAST_CHECK_CACHE_KEY = 'bounce-mailbox.last-check';

    public function __construct(private OpenBounceMailbox $openBounceMailbox) {}

    /**
     * @return CheckResult
     */
    public function __invoke(): array
    {
        $messages = 0;
        $bounces = 0;

        try {
            $connection = ($this->openBounceMailbox)();

            try {
                foreach ($connection->messages() as $number => $uid) {
                    $rememberKey = 'bounce-mailbox.skipped:'.sha1($uid);

                    if (Cache::has($rememberKey)) {
                        continue;
                    }

                    if ($messages === self::MAX_MESSAGES) {
                        break;
                    }

                    $messages++;
                    $notifications = BounceMessage::notificationsIn($connection->fetch($number));

                    if ($notifications === []) {
                        Cache::put($rememberKey, true, now()->addDays(self::REMEMBER_DAYS));

                        continue;
                    }

                    foreach ($notifications as $notification) {
                        BounceEvent::record(BounceProvider::Mailbox, $notification);
                        $bounces++;
                    }

                    $connection->delete($number);
                }
            } finally {
                $connection->close();
            }
        } catch (Throwable $exception) {
            Log::warning('The bounce mailbox could not be checked: '.$exception->getMessage());

            return $this->remember($messages, $bounces, $exception->getMessage());
        }

        return $this->remember($messages, $bounces, null);
    }

    /**
     * The outcome of the last check, if there was one.
     *
     * @return CheckResult|null
     */
    public static function lastCheck(): ?array
    {
        $lastCheck = Cache::get(self::LAST_CHECK_CACHE_KEY);

        if (! is_array($lastCheck) || ! is_string($lastCheck['checked_at'] ?? null)) {
            return null;
        }

        return [
            'checked_at' => $lastCheck['checked_at'],
            'messages' => (int) ($lastCheck['messages'] ?? 0),
            'bounces' => (int) ($lastCheck['bounces'] ?? 0),
            'error' => is_string($lastCheck['error'] ?? null) ? $lastCheck['error'] : null,
        ];
    }

    /**
     * @return CheckResult
     */
    private function remember(int $messages, int $bounces, ?string $error): array
    {
        $result = ['checked_at' => now()->toIso8601String(), 'messages' => $messages, 'bounces' => $bounces, 'error' => $error];

        Cache::forever(self::LAST_CHECK_CACHE_KEY, $result);

        return $result;
    }
}
