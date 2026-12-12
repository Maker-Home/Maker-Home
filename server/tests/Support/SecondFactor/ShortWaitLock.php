<?php

declare(strict_types=1);

namespace Tests\Support\SecondFactor;

use App\Contracts\NamedLock;
use Illuminate\Database\ConnectionInterface;

/**
 * The real named lock, waiting a twentieth of a second at most: a test that holds a lock elsewhere sees
 * what waits for it give up at once, where the real wait would hold the run for seconds.
 */
final readonly class ShortWaitLock implements NamedLock
{
    /** The longest wait, in seconds. */
    private const float LONGEST_WAIT = 0.05;

    /**
     * @param  NamedLock  $locks  The real lock.
     */
    public function __construct(private NamedLock $locks) {}

    /**
     * Take a lock until the transaction ends, waiting at most the longest wait.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long the caller would wait.
     * @param  ?ConnectionInterface  $connection  The connection.
     */
    #[\Override]
    public function acquireForTransaction(string $name, float $waitSeconds, ?ConnectionInterface $connection = null): bool
    {
        return $this->locks->acquireForTransaction($name, min($waitSeconds, self::LONGEST_WAIT), $connection);
    }

    /**
     * Take a session lock, waiting at most the longest wait.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long the caller would wait.
     */
    #[\Override]
    public function acquireForSession(string $name, float $waitSeconds): bool
    {
        return $this->locks->acquireForSession($name, min($waitSeconds, self::LONGEST_WAIT));
    }

    /**
     * Release a session lock.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function releaseForSession(string $name): bool
    {
        return $this->locks->releaseForSession($name);
    }

    /**
     * Whether the lock is held.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function isHeld(string $name): bool
    {
        return $this->locks->isHeld($name);
    }
}
