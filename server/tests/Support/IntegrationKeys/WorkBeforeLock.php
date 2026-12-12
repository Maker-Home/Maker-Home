<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

use App\Contracts\NamedLock;
use Closure;
use Illuminate\Database\ConnectionInterface;

/**
 * The real named locks, with some work done once just before the first lock taken for a transaction:
 * what another run would have done after a command made its check and before it took its lock, so a
 * test reaches the command's check made again under the lock.
 */
final class WorkBeforeLock implements NamedLock
{
    /** Whether the work is still to be done. */
    private bool $waiting = true;

    /**
     * @param  NamedLock  $locks  The real locks.
     * @param  Closure(): void  $work  The work, done once.
     */
    public function __construct(private readonly NamedLock $locks, private readonly Closure $work) {}

    /**
     * Do the work the first time, then take the lock.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait.
     * @param  ?ConnectionInterface  $connection  The connection whose transaction holds it.
     */
    #[\Override]
    public function acquireForTransaction(string $name, float $waitSeconds, ?ConnectionInterface $connection = null): bool
    {
        if ($this->waiting) {
            $this->waiting = false;
            ($this->work)();
        }

        return $this->locks->acquireForTransaction($name, $waitSeconds, $connection);
    }

    /**
     * Take a session lock.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait.
     */
    #[\Override]
    public function acquireForSession(string $name, float $waitSeconds): bool
    {
        return $this->locks->acquireForSession($name, $waitSeconds);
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
