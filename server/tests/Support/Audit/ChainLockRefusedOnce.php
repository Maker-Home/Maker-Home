<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\NamedLock;
use Illuminate\Database\ConnectionInterface;

/**
 * The named lock for the audit tests that must see a commit fail as its entries are written: the first
 * lock asked for until a transaction ends is refused, as when another commit held the chain's lock for
 * the whole wait, and every later question goes to the real lock.
 */
final class ChainLockRefusedOnce implements NamedLock
{
    /** Whether the one refusal has been given. */
    private bool $refused = false;

    /**
     * @param  NamedLock  $real  The lock that answers after the refusal.
     */
    public function __construct(private readonly NamedLock $real) {}

    /**
     * Refuse the first time, then take the lock for real.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait.
     * @param  ?ConnectionInterface  $connection  The connection whose transaction holds it.
     */
    #[\Override]
    public function acquireForTransaction(string $name, float $waitSeconds, ?ConnectionInterface $connection = null): bool
    {
        if (! $this->refused) {
            $this->refused = true;

            return false;
        }

        return $this->real->acquireForTransaction($name, $waitSeconds, $connection);
    }

    /**
     * The real lock's answer.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait.
     */
    #[\Override]
    public function acquireForSession(string $name, float $waitSeconds): bool
    {
        return $this->real->acquireForSession($name, $waitSeconds);
    }

    /**
     * The real lock's answer.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function releaseForSession(string $name): bool
    {
        return $this->real->releaseForSession($name);
    }

    /**
     * The real lock's answer.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function isHeld(string $name): bool
    {
        return $this->real->isHeld($name);
    }
}
