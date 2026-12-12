<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\NamedLock;
use App\Services\Permissions\RoleService;
use Closure;
use Illuminate\Database\ConnectionInterface;

/**
 * The named lock, with two things a test of the roles' lock needs: a wait that is never longer than a
 * test can afford, and a change that crosses. The crossing change runs once, the first time the roles'
 * lock is asked for, just before it is taken: so it stands for another change that held the lock, and
 * committed, while this one waited, and a change that read what it decides on before taking the lock
 * would act on what was there before it.
 */
final class CrossingRolesLock implements NamedLock
{
    /** @var ?Closure(): void The crossing change, until it has run. */
    private ?Closure $crossing;

    /**
     * @param  NamedLock  $locks  The real lock.
     * @param  ?Closure(): void  $crossing  The change that crosses; none for a lock that only waits less.
     * @param  float  $longestWait  The longest wait, in seconds.
     */
    public function __construct(
        private readonly NamedLock $locks,
        ?Closure $crossing = null,
        private readonly float $longestWait = 0.05,
    ) {
        $this->crossing = $crossing;
    }

    /**
     * Run the crossing change the first time the roles' lock is asked for, then take the lock.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait, cut to the longest.
     * @param  ?ConnectionInterface  $connection  The connection.
     */
    #[\Override]
    public function acquireForTransaction(string $name, float $waitSeconds, ?ConnectionInterface $connection = null): bool
    {
        if ($name === RoleService::LOCK && $this->crossing !== null) {
            $crossing = $this->crossing;
            $this->crossing = null;
            $crossing();
        }

        return $this->locks->acquireForTransaction($name, min($waitSeconds, $this->longestWait), $connection);
    }

    /**
     * Take a session lock, waiting at most the longest wait.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait.
     */
    #[\Override]
    public function acquireForSession(string $name, float $waitSeconds): bool
    {
        return $this->locks->acquireForSession($name, min($waitSeconds, $this->longestWait));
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
