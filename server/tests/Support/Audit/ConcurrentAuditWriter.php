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
 * the test lets every writer go at the same moment. The two go in rounds: each holds a session lock of
 * its own named for the round it is in, and after committing a round it waits for its partner's lock of
 * that round to be let go, so neither starts the next round before the other has committed this one.
 * Each round the two start together and meet at the chain's lock, whatever the machine's speed, and
 * neither can commit all its rounds before the other begins.
 */
final class ConcurrentAuditWriter
{
    /**
     * The `php -r` code that starts one writer.
     *
     * @param  string  $label  Names the writer's records and its locks of each round.
     * @param  int  $transactions  How many transactions it commits, one a round.
     * @param  string  $gate  The session lock the writer waits at before it starts.
     * @param  string  $partner  The label of the other writer, whose round it waits for.
     */
    public static function command(string $label, int $transactions, string $gate, string $partner): string
    {
        return 'require "vendor/autoload.php"; '
            .'\Tests\Support\Audit\ConcurrentAuditWriter::run('.var_export($label, true).', '.$transactions.', '.var_export($gate, true).', '.var_export($partner, true).');';
    }

    /**
     * Boot the application and commit, each transaction making two records and changing the first, one
     * transaction a round, waiting after each for the partner to commit its own of the round.
     *
     * @param  string  $label  Names the writer's records and its locks of each round.
     * @param  int  $transactions  How many transactions to commit.
     * @param  string  $gate  The session lock to wait at before starting.
     * @param  string  $partner  The label of the other writer.
     *
     * @throws \RuntimeException When the gate did not open, or the partner did not end a round, within a minute.
     */
    public static function run(string $label, int $transactions, string $gate, string $partner): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('concurrencyTest')));
        $locks = $app->make(NamedLock::class);
        // The lock of the first round is held before the writer says it is ready, and so before the test opens the gate.
        if (! $locks->acquireForSession(self::round($label, 0), 60.0)) {
            throw new \RuntimeException('The first round could not be held.');
        }
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        for ($index = 0; $index < $transactions; $index++) {
            DB::transaction(function () use ($label, $index): void {
                $first = Things::create(['name' => "{$label}-{$index}-a"]);
                Things::create(['name' => "{$label}-{$index}-b"]);
                $first->name = "{$label}-{$index}-a2";
                $first->save();
            });
            // The next round is held before this one is let go, so the partner never finds a round of this
            // writer's free before the writer has committed it.
            if (! $locks->acquireForSession(self::round($label, $index + 1), 60.0)) {
                throw new \RuntimeException('The next round could not be held.');
            }
            $locks->releaseForSession(self::round($label, $index));
            if (! $locks->acquireForSession(self::round($partner, $index), 60.0)) {
                throw new \RuntimeException('The partner did not end its round.');
            }
            $locks->releaseForSession(self::round($partner, $index));
        }
        $locks->releaseForSession(self::round($label, $transactions));
    }

    /**
     * The name of a writer's session lock for one round, held while it has not committed that round.
     *
     * @param  string  $label  The writer's label.
     * @param  int  $round  The round.
     */
    private static function round(string $label, int $round): string
    {
        return "test.round:{$label}-{$round}";
    }
}
