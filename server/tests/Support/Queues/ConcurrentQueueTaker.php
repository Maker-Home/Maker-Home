<?php

declare(strict_types=1);

namespace Tests\Support\Queues;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\QueueKey;
use App\Models\People\Person;
use App\Services\Queues\QueueItems;
use App\Services\Queues\QueueSettings;
use App\Support\Queues\QueueDeclarations;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that takes one queue item for one person, for the test of two takes at once: two
 * of these run together against the run's database, each booting the application afresh, so their takes
 * truly meet. Started as `php -r` with the run's environment; once booted it says `ready` on a line of
 * its own and waits at the gate, a session lock the test holds, then takes and prints the outcome: `taken`
 * or the refusal's code.
 */
final class ConcurrentQueueTaker
{
    /**
     * The `php -r` code that starts one taker.
     *
     * @param  QueueKey  $queue  The queue.
     * @param  string  $itemId  The item's id.
     * @param  string  $personId  Who takes it.
     * @param  string  $gate  The session lock to wait at before taking.
     */
    public static function command(QueueKey $queue, string $itemId, string $personId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\Tests\Support\Queues\ConcurrentQueueTaker::run('.var_export($queue->value, true).', '.var_export($itemId, true).', '.var_export($personId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and take the item.
     *
     * @param  string  $queue  The queue's key.
     * @param  string  $itemId  The item's id.
     * @param  string  $personId  Who takes it.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the item or the person is not there.
     */
    public static function run(string $queue, string $itemId, string $personId, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $declaration = $app->make(QueueDeclarations::class)->find(QueueKey::from($queue)) ?? throw new \RuntimeException('No such queue.');
        $item = $app->make(QueueItems::class)->find($app->make(QueueSettings::class)->of($declaration), $itemId) ?? throw new \RuntimeException('No such item.');
        $person = (new Person)->newQuery()->where('public_id', $personId)->first() ?? throw new \RuntimeException('No such person.');
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $outcome = $app->make(QueueItems::class)->take($item, $person);
        fwrite(STDOUT, $outcome instanceof Refusal ? $outcome->code->value : 'taken');
    }
}
