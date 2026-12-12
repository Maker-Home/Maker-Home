<?php

declare(strict_types=1);

namespace Tests\Support\Settings;

use App\Contracts\NamedLock;
use Illuminate\Database\ConnectionInterface;

/**
 * The locks as a run meets them while another run holds one session lock: that one is never taken, and
 * every other lock is the real one's.
 */
final readonly class HeldByAnotherRunLock implements NamedLock
{
    /**
     * @param  NamedLock  $locks  The real locks.
     * @param  string  $held  The session lock another run holds.
     */
    public function __construct(private NamedLock $locks, private string $held) {}

    /**
     * The real lock.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait.
     * @param  ?ConnectionInterface  $connection  The connection.
     */
    #[\Override]
    public function acquireForTransaction(string $name, float $waitSeconds, ?ConnectionInterface $connection = null): bool
    {
        return $this->locks->acquireForTransaction($name, $waitSeconds, $connection);
    }

    /**
     * Not taken for the lock another run holds; the real lock otherwise.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait.
     */
    #[\Override]
    public function acquireForSession(string $name, float $waitSeconds): bool
    {
        return $name !== $this->held && $this->locks->acquireForSession($name, $waitSeconds);
    }

    /**
     * The real lock.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function releaseForSession(string $name): bool
    {
        return $this->locks->releaseForSession($name);
    }

    /**
     * Held for the lock another run holds; the real answer otherwise.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function isHeld(string $name): bool
    {
        return $name === $this->held || $this->locks->isHeld($name);
    }
}
