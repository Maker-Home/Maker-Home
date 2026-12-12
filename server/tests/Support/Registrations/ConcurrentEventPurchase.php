<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\Registrations\EventWalkInCode;
use App\Services\Events\EventRepository;
use App\Services\Registrations\EventPurchases;
use App\Support\Refusal;
use App\Support\Registrations\EventPurchaseAsk;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which a nonmember buys a seat at an event at the same moment as others, for the
 * tests of things sent together: several run together against the run's database, each booting the
 * application afresh, so their purchases truly meet. Started as `php -r` with the run's environment; once
 * booted it says `ready` on a line of its own and waits at the gate, a session lock the test holds, then
 * opens the purchase and prints `held`, or the refusal's code. An exception is left to end the process
 * with its message, which the test reads as a failure.
 */
final class ConcurrentEventPurchase
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $eventId  The public id of the event.
     * @param  string  $email  The email the nonmember types.
     * @param  string  $address  The caller's address it comes from.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $gate  The session lock to wait at.
     * @param  ?string  $walkInCodeId  The public id of the event walk-in code the seat is bought with, its secret taken as proven; null for none.
     * @param  ?string  $levelId  The public id of the pricing level the seat is of; null for the event's one level.
     */
    public static function command(string $eventId, string $email, string $address, string $currency, string $gate, ?string $walkInCodeId = null, ?string $levelId = null): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$eventId, $email, $address, $currency, $gate])).', '.var_export($walkInCodeId, true).', '.var_export($levelId, true).');';
    }

    /**
     * Boot the application, wait at the gate and buy.
     *
     * @param  string  $eventId  The event's public id.
     * @param  string  $email  The email typed.
     * @param  string  $address  The caller's address.
     * @param  string  $currency  The organization's currency.
     * @param  string  $gate  The session lock to wait at.
     * @param  ?string  $walkInCodeId  The public id of the event walk-in code the seat is bought with; null for none.
     * @param  ?string  $levelId  The public id of the pricing level the seat is of; null for the event's one level.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $eventId, string $email, string $address, string $currency, string $gate, ?string $walkInCodeId = null, ?string $levelId = null): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[SystemSettings::ORGANIZATION_CURRENCY] = $currency;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $event = $app->make(EventRepository::class)->find($eventId) ?? throw new \RuntimeException('No such event.');
        $code = $walkInCodeId === null ? null : ((new EventWalkInCode)->newQuery()->where('public_id', $walkInCodeId)->first() ?? throw new \RuntimeException('No such code.'));
        $purchases = $app->make(EventPurchases::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $purchases->start(new EventPurchaseAsk($event, null, true, [], 'Sample Buyer', $email, null, [], $address, walkInCode: $code, pricingLevelIds: $levelId === null ? [] : [$levelId]));
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'held');
    }
}
