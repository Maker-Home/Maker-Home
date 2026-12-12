<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\NamedLock;
use Illuminate\Database\ConnectionInterface;

/**
 * The named lock that says each lock asked for until a transaction ends, by name, to a note the test
 * keeps beside the statements it sees, so a test reads which lock was taken before which statement. The
 * real lock answers.
 */
final readonly class NotedNamedLock implements NamedLock
{
    /**
     * @param  NamedLock  $real  The lock that answers.
     * @param  \Closure(string): void  $note  Told `lock <name>` for each lock asked for.
     */
    public function __construct(private NamedLock $real, private \Closure $note) {}

    /**
     * Note the lock, then take it for real.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait.
     * @param  ?ConnectionInterface  $connection  The connection whose transaction holds it.
     */
    #[\Override]
    public function acquireForTransaction(string $name, float $waitSeconds, ?ConnectionInterface $connection = null): bool
    {
        ($this->note)('lock '.$name);

        return $this->real->acquireForTransaction($name, $waitSeconds, $connection);
    }

    /**
     * As the real lock.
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
     * As the real lock.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function releaseForSession(string $name): bool
    {
        return $this->real->releaseForSession($name);
    }

    /**
     * As the real lock.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function isHeld(string $name): bool
    {
        return $this->real->isHeld($name);
    }
}
