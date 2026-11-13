<?php

declare(strict_types=1);

namespace Tests\Support\JobQueue;

use App\Jobs\JobQueue\QueuedJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A queued job for the tests that is not a {@see QueuedJob}: it sets no bounds of its
 * own, as a queued listener or a notification does not, and keeps its data in a private property, which
 * PHP serializes with NUL bytes in its name. Under the name `fail` it throws; under the name `statement`
 * it runs a statement the database refuses, binding a value the failure must not show.
 */
final class BoundlessJob implements ShouldQueue
{
    use Queueable;

    /** The value the refused statement binds. */
    public const string BOUND_VALUE = 'boundSecretValue';

    /**
     * @param  string  $name  What the job does: `fail`, `statement`, or anything else to succeed.
     */
    public function __construct(private readonly string $name) {}

    /**
     * Succeed, or fail as named.
     *
     * @param  ConnectionInterface  $database  The database the refused statement runs on.
     *
     * @throws \RuntimeException When the name is `fail`.
     */
    public function handle(ConnectionInterface $database): void
    {
        if ($this->name === 'fail') {
            throw new \RuntimeException('The boundless job was told to fail.');
        }
        if ($this->name === 'statement') {
            $database->select('select cast(? as integer)', [self::BOUND_VALUE]);
        }
    }
}
