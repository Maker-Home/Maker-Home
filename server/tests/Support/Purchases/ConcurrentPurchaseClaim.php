<?php

declare(strict_types=1);

namespace Tests\Support\Purchases;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\PurchasePrices;
use App\Services\Purchases\Purchases;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that claims the use of the discount code kept with a purchase at the same moment as
 * others, as the transaction that orders the purchase's charge does, for the tests of things sent together:
 * several run together against the run's database, each booting the application afresh, so their claims
 * truly meet. Started as `php -r` with the run's environment; once booted it says `ready` on a line of its
 * own and waits at the gate, a session lock the test holds, then locks the purchase and claims in a
 * transaction of its own, and prints `claimed`, or the refusal's code.
 */
final class ConcurrentPurchaseClaim
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $purchaseId  The purchase's public id.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $purchaseId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$purchaseId, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and claim.
     *
     * @param  string  $purchaseId  The purchase's public id.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the purchase is not there.
     */
    public static function run(string $purchaseId, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $purchases = $app->make(Purchases::class);
        $purchase = $purchases->find($purchaseId) ?? throw new \RuntimeException('No such purchase.');
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $prices = $app->make(PurchasePrices::class);
        $refused = $app->make(ConnectionInterface::class)->transaction(static fn (): ?object => $prices->claim($purchases->locked($purchase)));
        fwrite(STDOUT, $refused === null ? 'claimed' : $refused->code->value);
    }
}
