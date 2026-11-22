<?php

declare(strict_types=1);

namespace Tests\Support\Search;

use App\Contracts\SettingsReader;
use App\Services\RateLimits\AfterTransactions;
use App\Services\Search\SearchCircuitBreaker;
use App\Support\Database\TransactionTry;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolver;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The search engine's circuit breaker for a test with no application and no database (docs/design.md
 * ADM-13): its counts in a cache in memory of the test's own, and a connection that never opens a
 * transaction, so every count is written at once. The cache's clock is Carbon's, which a test moves.
 */
final class MemoryCircuitBreaker
{
    /**
     * A breaker over a cache in memory.
     *
     * @param  SettingsReader  $settings  How many in a row, and how long a pause.
     * @param  ?LoggerInterface  $log  Where a pause is noted; nowhere when null.
     */
    public static function make(SettingsReader $settings, ?LoggerInterface $log = null): SearchCircuitBreaker
    {
        $cache = new Repository(new ArrayStore);
        $connections = new ConnectionResolver(['memory' => new Connection(static fn (): never => throw new \LogicException('The breaker\'s test opens no database.'))]);
        $connections->setDefaultConnection('memory');

        return new SearchCircuitBreaker(new RateLimiter($cache), $cache, $settings, new AfterTransactions($connections, new TransactionTry), $log ?? new NullLogger);
    }
}
