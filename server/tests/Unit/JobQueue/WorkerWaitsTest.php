<?php

declare(strict_types=1);

namespace Tests\Unit\JobQueue;

use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Support\JobQueue\LongQueue;
use App\Support\JobQueue\WorkerWaits;
use PHPUnit\Framework\TestCase;

/**
 * A worker of the default queue connection waits on the database for no longer than lets a job held
 * there end before the connection hands it to a second worker (docs/design.md R86): the longest limit a
 * job of the connection declares and one statement's wait stay under its retry_after. The long worker,
 * on the long connection, and every other process keep the database's defaults.
 */
final class WorkerWaitsTest extends TestCase
{
    /** The two waits, as the connector is given them. */
    private const array WAITS = ['statement_timeout' => WorkerWaits::STATEMENT_SECONDS.'s', 'lock_timeout' => WorkerWaits::LOCK_SECONDS.'s'];

    public function test_a_worker_of_the_default_connection_is_given_both_waits(): void
    {
        foreach ([
            ['artisan', 'queue:work'],
            ['artisan', 'queue:work', '--queue=pluginCalls,default,webhookDeliveries', '--sleep=3'],
            ['artisan', 'queue:work', WorkerWaits::CONNECTION, '--queue=webhookDeliveries'],
        ] as $arguments) {
            $this->assertSame(self::WAITS, WorkerWaits::serverOptions('cli', $arguments), implode(' ', $arguments));
        }
    }

    public function test_the_long_worker_and_every_other_process_keep_the_databases_defaults(): void
    {
        $this->assertSame([], WorkerWaits::serverOptions('cli', ['artisan', 'queue:work', LongQueue::CONNECTION, '--queue='.LongQueue::CONNECTION]));
        $this->assertSame([], WorkerWaits::serverOptions('cli', ['artisan', 'schedule:work']));
        $this->assertSame([], WorkerWaits::serverOptions('cli', ['vendor/bin/phpunit']));
        $this->assertSame([], WorkerWaits::serverOptions('fpm-fcgi', ['artisan', 'queue:work']));
    }

    public function test_a_job_held_on_the_database_ends_before_the_default_connection_hands_it_on(): void
    {
        $queue = require dirname(__DIR__, 3).'/config/queue.php';
        $this->assertIsArray($queue);
        $retryAfter = $queue['connections'][WorkerWaits::CONNECTION]['retry_after'] ?? null;
        $this->assertIsInt($retryAfter);

        $this->assertSame(WorkerWaits::CONNECTION, $queue['default'], 'The waits are the default connection\'s.');
        $this->assertLessThan($retryAfter, WorkIncomingWebhooks::TIMEOUT_SECONDS + WorkerWaits::STATEMENT_SECONDS, 'The longest limit and one statement\'s wait stay under the hand-on time.');
        $this->assertLessThanOrEqual(WorkerWaits::STATEMENT_SECONDS, WorkerWaits::LOCK_SECONDS);
    }

    public function test_every_production_worker_but_the_long_worker_is_given_the_waits_by_its_own_command(): void
    {
        $compose = (string) file_get_contents(dirname(__DIR__, 4).'/production/compose.yml');
        preg_match_all('/^    (mh-[a-z-]*worker):\n(?:        .*\n)*?        command: (\[.*\])$/m', $compose, $workers, PREG_SET_ORDER);
        $given = [];
        foreach ($workers as [, $service, $command]) {
            $arguments = json_decode($command, true);
            $this->assertIsArray($arguments);
            // `php [-d setting] <artisan> queue:work ...`: PHP keeps its own options, so the process's command
            // line starts at the artisan script.
            $artisan = array_search(true, array_map(static fn (mixed $argument): bool => is_string($argument) && str_ends_with($argument, '/artisan'), $arguments), true);
            $this->assertIsInt($artisan, "{$service} runs artisan.");
            $given[$service] = WorkerWaits::serverOptions('cli', array_values(array_map(strval(...), array_slice($arguments, $artisan)))) !== [];
        }

        $this->assertSame(['mh-worker' => true, 'mh-long-worker' => false], $given);
    }
}
