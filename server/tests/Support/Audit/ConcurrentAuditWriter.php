<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\ActorContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that commits audited changes as fast as it can, for the chain test: two of
 * these run at once against the run's database, each booting the application afresh, so their commits
 * truly meet at the chain's lock.
 *
 * Started as `php -r` with the run's environment, which names the run's database and master key.
 */
final class ConcurrentAuditWriter
{
    /**
     * The `php -r` code that starts one writer.
     *
     * @param  string  $label  Names the writer's records.
     * @param  int  $transactions  How many transactions it commits.
     */
    public static function command(string $label, int $transactions): string
    {
        return 'require "vendor/autoload.php"; '
            .'\Tests\Support\Audit\ConcurrentAuditWriter::run('.var_export($label, true).', '.$transactions.');';
    }

    /**
     * Boot the application and commit, each transaction making two records and changing the first.
     *
     * @param  string  $label  Names the writer's records.
     * @param  int  $transactions  How many transactions to commit.
     */
    public static function run(string $label, int $transactions): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('concurrencyTest')));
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
