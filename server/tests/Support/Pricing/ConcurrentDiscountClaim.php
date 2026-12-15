<?php

declare(strict_types=1);

namespace Tests\Support\Pricing;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\Pricing\ClaimingOrderType;
use App\Models\People\Person;
use App\Models\Pricing\DiscountRedemption;
use App\Services\Pricing\DiscountRedemptions;
use App\Support\Pricing\ClaimingOrder;
use App\Support\Pricing\ClaimingOrders;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that claims a use of a discount code for an order at the same moment as others,
 * for the tests of things sent together: several run together against the run's database, each booting
 * the application afresh, so their claims truly meet. Started as `php -r` with the run's environment;
 * once booted it says `ready` on a line of its own and waits at the gate, a session lock the test holds,
 * then claims in a transaction of its own and prints `claimed`, or the refusal's code. Its order is made up,
 * so no part answers for its type there, and it counts as live, as in the test that started it.
 */
final class ConcurrentDiscountClaim
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $code  The code as typed.
     * @param  string  $payerId  The payer's public id.
     * @param  string  $order  The order's reference.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $code, string $payerId, string $order, string $day, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$code, $payerId, $order, $day, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and claim.
     *
     * @param  string  $code  The code as typed.
     * @param  string  $payerId  The payer's public id.
     * @param  string  $order  The reference of the order, a registration.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the payer is not there.
     */
    public static function run(string $code, string $payerId, string $order, string $day, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $app->instance(ClaimingOrders::class, new ClaimingOrders);
        $app->forgetInstance(DiscountRedemptions::class);
        $payer = (new Person)->newQuery()->where('public_id', $payerId)->first() ?? throw new \RuntimeException('No such payer.');
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $redemptions = $app->make(DiscountRedemptions::class);
        $result = $app->make(ConnectionInterface::class)->transaction(static fn (): DiscountRedemption|Refusal => $redemptions->claim($code, $payer, new ClaimingOrder(ClaimingOrderType::SessionRegistration, $order), $day));
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'claimed');
    }
}
