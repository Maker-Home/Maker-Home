<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\SettingsReader;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Search\SearchSettings;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Psr\Log\LoggerInterface;

/**
 * The search engine's circuit breaker (docs/design.md ADM-13, SEC-48): while the engine does not answer,
 * search stops asking it, so a slow engine holds no more than a few of the server's workers.
 *
 * Each call the engine left without a whole answer, timed out or not connected, is counted; an answer of
 * any type clears the count. Once {@see SearchSettings::FAILURES_BEFORE_PAUSE} calls in a row have gone
 * so, search pauses for {@see SearchSettings::PAUSE_SECONDS}: no call is made, and every one is answered
 * as not working at once. Once the pause ends, one call alone is let through, to try the engine again; the
 * others are answered as not working until it answers. Its answer closes the breaker, and its failure
 * starts the pause again.
 *
 * The count, the pause and the one trial are in the cache every server process shares, counted with
 * Laravel's limiter as the other limits of the server are, and each count is written outside any
 * transaction, so a rollback takes none of them back ({@see AfterTransactions}).
 */
final readonly class SearchCircuitBreaker
{
    /** The count of calls in a row that had no whole answer. */
    public const string FAILURES = 'search.engine.failures';

    /** Set while search pauses. */
    public const string PAUSED = 'search.engine.paused';

    /** Set while one call tries the engine again. */
    public const string TRIAL = 'search.engine.trial';

    /**
     * @param  RateLimiter  $limiter  Counts the calls with no whole answer.
     * @param  Repository  $cache  The cache every server process shares, which holds the pause and the trial.
     * @param  SettingsReader  $settings  How many in a row, and how long a pause.
     * @param  AfterTransactions  $after  Writes each count outside any transaction.
     * @param  LoggerInterface  $log  Where a pause is noted.
     */
    public function __construct(
        private RateLimiter $limiter,
        private Repository $cache,
        private SettingsReader $settings,
        private AfterTransactions $after,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether a call may be made of the engine now: not while search pauses, and after a pause only for
     * the one call that tries the engine again.
     */
    public function allows(): bool
    {
        if ($this->cache->has(self::PAUSED)) {
            return false;
        }
        if ($this->limiter->attempts(self::FAILURES) < $this->settings->integer(SearchSettings::FAILURES_BEFORE_PAUSE)) {
            return true;
        }

        return $this->cache->add(self::TRIAL, true, $this->pauseSeconds());
    }

    /**
     * Count a call the engine left without a whole answer, and pause search once there have been enough in
     * a row.
     */
    public function failed(): void
    {
        $this->after->run(function (): void {
            $failures = $this->limiter->hit(self::FAILURES, $this->countSeconds());
            if ($failures < $this->settings->integer(SearchSettings::FAILURES_BEFORE_PAUSE)) {
                return;
            }
            $this->cache->put(self::PAUSED, true, $this->pauseSeconds());
            $this->cache->forget(self::TRIAL);
            $this->log->warning('The search engine did not answer, so search pauses before asking it again', ['callsWithoutAnswer' => $failures, 'pauseSeconds' => $this->pauseSeconds()]);
        });
    }

    /**
     * Clear the count after a call the engine answered, whatever it answered.
     */
    public function answered(): void
    {
        if ($this->limiter->attempts(self::FAILURES) === 0 && ! $this->cache->has(self::TRIAL)) {
            return;
        }
        $this->after->run(function (): void {
            $this->limiter->clear(self::FAILURES);
            $this->cache->forget(self::TRIAL);
        });
    }

    /**
     * The seconds of a pause.
     */
    private function pauseSeconds(): int
    {
        return $this->settings->integer(SearchSettings::PAUSE_SECONDS);
    }

    /**
     * The seconds a count stands with no new failure: long enough to outlast a pause and its trial, so the
     * trial is the one call let through after it.
     */
    private function countSeconds(): int
    {
        return 10 * $this->pauseSeconds();
    }
}
