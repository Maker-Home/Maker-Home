<?php

declare(strict_types=1);

namespace Tests\Support\JobQueue;

use App\Jobs\JobQueue\QueuedJob;
use Illuminate\Database\ConnectionInterface;
use Tests\Support\Audit\Things;

/**
 * A queued job for the tests: it saves an audited thing under its name, so a test reads from the trail who
 * the job's write was recorded as. Under the name `fail` it throws instead, on every attempt.
 */
final class WriteThingJob extends QueuedJob
{
    /**
     * @param  string  $name  The thing's name, unique to the test.
     */
    public function __construct(public readonly string $name) {}

    /**
     * Save the thing, or fail.
     *
     * @param  ConnectionInterface  $database  The thing's transaction.
     *
     * @throws \RuntimeException When the name is `fail`.
     */
    public function handle(ConnectionInterface $database): void
    {
        if ($this->name === 'fail') {
            throw new \RuntimeException('The job was told to fail.');
        }
        $database->transaction(function (): void {
            Things::create(['name' => $this->name]);
        });
    }
}
