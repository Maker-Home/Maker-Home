<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty;

use Illuminate\Session\DatabaseSessionHandler;

/**
 * A store of browsers' sessions that keeps them as the database store does and, each time a session is
 * read or written, notes whether the lock on that session was free then ({@see LockProbe}): for the
 * test that a call holds its browser's session from before it is read until after it is written.
 */
final class LockProbingSessions implements \SessionHandlerInterface
{
    /** @var list<array{0: string, 1: string, 2: bool}> Each read and write: what, of which session, and whether its lock was free. */
    public array $seen = [];

    /**
     * @param  DatabaseSessionHandler  $inner  The database store it keeps the sessions in.
     * @param  LockProbe  $probe  Tries the lock.
     */
    public function __construct(
        private readonly DatabaseSessionHandler $inner,
        private readonly LockProbe $probe,
    ) {}

    /**
     * Open the store.
     *
     * @param  string  $path  Unused.
     * @param  string  $name  Unused.
     */
    #[\Override]
    public function open(string $path, string $name): bool
    {
        return $this->inner->open($path, $name);
    }

    /**
     * Close the store.
     */
    #[\Override]
    public function close(): bool
    {
        return $this->inner->close();
    }

    /**
     * Read a session, noting whether its lock was free.
     *
     * @param  string  $id  The session's id.
     */
    #[\Override]
    public function read(string $id): string|false
    {
        $this->seen[] = ['read', $id, $this->probe->isFree($id)];

        return $this->inner->read($id);
    }

    /**
     * Write a session, noting whether its lock was free.
     *
     * @param  string  $id  The session's id.
     * @param  string  $data  What it holds.
     */
    #[\Override]
    public function write(string $id, string $data): bool
    {
        $this->seen[] = ['write', $id, $this->probe->isFree($id)];

        return $this->inner->write($id, $data);
    }

    /**
     * Remove a session.
     *
     * @param  string  $id  The session's id.
     */
    #[\Override]
    public function destroy(string $id): bool
    {
        return $this->inner->destroy($id);
    }

    /**
     * Remove the sessions past their life.
     *
     * @param  int  $max_lifetime  Their life, in seconds.
     */
    #[\Override]
    public function gc(int $max_lifetime): int
    {
        return $this->inner->gc($max_lifetime);
    }
}
