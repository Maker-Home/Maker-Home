<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that commits audited changes as fast as it can, for the chain test: two of
 * these run at once against the run's database, each booting the application afresh, so their commits
 * truly meet at the chain's lock.
 *
 * Started as `php -r` with the run's environment, which names the run's database and master key. Once
 * booted it says `ready` on a line of its own and waits at the gate, a session lock the test holds, so
 * the test lets every writer go at the same moment.
 */
final class ConcurrentAuditWriter
{
    /**
     * The `php -r` code that starts one writer.
     *
     * @param  string  $label  Names the writer's records.
     * @param  int  $transactions  How many transactions it commits.
     * @param  string  $gate  The session lock the writer waits at before it starts.
     */
    public static function command(string $label, int $transactions, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\Tests\Support\Audit\ConcurrentAuditWriter::run('.var_export($label, true).', '.$transactions.', '.var_export($gate, true).');';
    }

    /**
     * Boot the application and commit, each transaction making two records and changing the first.
     *
     * @param  string  $label  Names the writer's records.
     * @param  int  $transactions  How many transactions to commit.
     * @param  string  $gate  The session lock to wait at before starting.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    public static function run(string $label, int $transactions, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('concurrencyTest')));
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        for ($index = 0; $index < $transactions; $index++) {
            DB::transaction(function () use ($label, $index): void {
                $first = Things::create(['name' => "{$label}-{$index}-a"]);
                Things::create(['name' => "{$label}-{$index}-b"]);
                $first->name = "{$label}-{$index}-a2";
                $first->save();
            });
        }
    }
}
