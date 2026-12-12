<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\NamedLock;
use Illuminate\Database\ConnectionInterface;

/**
 * The named lock for a test of two transactions at once: this connection holds a gate, a session lock
 * that another connection waits on before it commits, and the first lock asked for until a transaction
 * ends opens the gate before it is taken for real. So the other connection commits while this one is
 * waiting at that lock, exactly between the two. Code that asks for no such lock never opens the gate,
 * and the two connections wait on each other until the database ends one of them.
 */
final class GateOpenedOnFirstLock implements NamedLock
{
    /** Whether the gate has been opened. */
    private bool $opened = false;

    /**
     * @param  NamedLock  $real  The lock that answers.
     * @param  string  $gate  The session lock this connection holds as the gate.
     */
    public function __construct(private readonly NamedLock $real, private readonly string $gate) {}

    /**
     * Open the gate the first time, then take the lock for real.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait.
     * @param  ?ConnectionInterface  $connection  The connection whose transaction holds it.
     */
    #[\Override]
    public function acquireForTransaction(string $name, float $waitSeconds, ?ConnectionInterface $connection = null): bool
    {
        if (! $this->opened) {
            $this->opened = true;
            $this->real->releaseForSession($this->gate);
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
