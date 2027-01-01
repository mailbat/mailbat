<?php

namespace App\Actions;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Whether the scheduler (`php artisan schedule:run` every minute) and the queue worker (`php artisan queue:work`) are
 * running: each leaves the time it last ran in the cache, and one that has not been heard from for STALE_MINUTES is
 * taken for stopped. Until a process is first heard from, the time is counted from when the status was first looked
 * at, so a new installation (or an emptied cache) gets no warning before it had the time to start.
 *
 * @phpstan-type ProcessStatus array{last_seen: CarbonInterface|null, is_stale: bool, minutes: int}
 */
class TrackBackgroundProcesses
{
    /**
     * The minutes without a sign of life after which a process is taken for stopped. A long job (an import run, a
     * backup) keeps the worker from looping for a while, so this is well above a minute.
     */
    public const int STALE_MINUTES = 5;

    /**
     * The seconds the worker waits before it writes its time again: it loops every few seconds.
     */
    private const int WORKER_RECORD_SECONDS = 30;

    public const string SCHEDULER_KEY = 'mailbat.heartbeat.scheduler';

    public const string WORKER_KEY = 'mailbat.heartbeat.worker';

    public const string WATCHED_SINCE_KEY = 'mailbat.heartbeat.watched_since';

    /**
     * When this worker process last wrote its time.
     */
    private static ?int $workerRecordedAt = null;

    /**
     * Called by the scheduler every minute (routes/console.php).
     */
    public function recordScheduler(): void
    {
        Cache::forever(self::SCHEDULER_KEY, now()->getTimestamp());
    }

    /**
     * Called on every loop of a queue worker (AppServiceProvider), written at most every WORKER_RECORD_SECONDS.
     */
    public function recordWorker(): void
    {
        $now = now()->getTimestamp();

        if (! is_null(self::$workerRecordedAt) && $now - self::$workerRecordedAt < self::WORKER_RECORD_SECONDS) {
            return;
        }

        Cache::forever(self::WORKER_KEY, $now);
        self::$workerRecordedAt = $now;
    }

    /**
     * Forget when this process last wrote the worker's time (for the tests, which run in one process).
     */
    public static function resetWorkerThrottle(): void
    {
        self::$workerRecordedAt = null;
    }

    /**
     * How the scheduler and the worker stand. The worker is null when the queue runs the jobs right away (the sync
     * driver), as then there is no worker to run.
     *
     * @return array{scheduler: ProcessStatus, worker: ProcessStatus|null}
     */
    public function status(): array
    {
        $times = Cache::many([self::SCHEDULER_KEY, self::WORKER_KEY, self::WATCHED_SINCE_KEY]);
        $watchedSince = $times[self::WATCHED_SINCE_KEY];

        if (! is_numeric($watchedSince)) {
            $watchedSince = now()->getTimestamp();
            Cache::forever(self::WATCHED_SINCE_KEY, $watchedSince);
        }

        return [
            'scheduler' => $this->statusOf($times[self::SCHEDULER_KEY], (int) $watchedSince),
            'worker' => config('queue.default') === 'sync' ? null : $this->statusOf($times[self::WORKER_KEY], (int) $watchedSince),
        ];
    }

    /**
     * @return ProcessStatus
     */
    private function statusOf(mixed $lastSeen, int $watchedSince): array
    {
        $lastSeen = is_numeric($lastSeen) ? now()->setTimestamp((int) $lastSeen) : null;
        $since = $lastSeen?->getTimestamp() ?? $watchedSince;
        $minutes = (int) floor(max(0, now()->getTimestamp() - $since) / 60);

        return ['last_seen' => $lastSeen, 'is_stale' => $minutes >= self::STALE_MINUTES, 'minutes' => $minutes];
    }
}
