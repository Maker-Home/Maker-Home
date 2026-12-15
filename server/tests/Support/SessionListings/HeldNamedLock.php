<?php

declare(strict_types=1);

namespace Tests\Support\SessionListings;

use App\Contracts\NamedLock;
use Illuminate\Database\ConnectionInterface;

/**
 * The named locks as another process holding some of them would leave them (docs/design.md EVT-13): a
 * lock the test names is never taken, as one held past the wait; every other is the real one's.
 */
final class HeldNamedLock implements NamedLock
{
    /** @var list<string> The names held elsewhere. */
    public array $held = [];

    /**
     * @param  NamedLock  $real  The real locks.
     */
    public function __construct(private readonly NamedLock $real) {}

    /**
     * Take a lock for the transaction, unless it is held elsewhere.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait.
     * @param  ?ConnectionInterface  $connection  The connection whose transaction holds it.
     */
    #[\Override]
    public function acquireForTransaction(string $name, float $waitSeconds, ?ConnectionInterface $connection = null): bool
    {
        return ! in_array($name, $this->held, true) && $this->real->acquireForTransaction($name, $waitSeconds, $connection);
    }

    /**
     * Take a lock for the session, unless it is held elsewhere.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait.
     */
    #[\Override]
    public function acquireForSession(string $name, float $waitSeconds): bool
    {
        return ! in_array($name, $this->held, true) && $this->real->acquireForSession($name, $waitSeconds);
    }

    /**
     * Let a session's lock go.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function releaseForSession(string $name): bool
    {
        return $this->real->releaseForSession($name);
    }

    /**
     * Whether a lock is held, here or elsewhere.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function isHeld(string $name): bool
    {
        return in_array($name, $this->held, true) || $this->real->isHeld($name);
    }
}
