<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Services\Registrations\SessionPurchases;
use App\Services\Registrations\WaitlistReader;
use App\Support\Refusal;
use App\Support\Registrations\SessionPurchaseAsk;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which a place on a waitlist made without signing in takes the seat offered to
 * it at the same moment as another, for the tests of things sent together. Started as `php -r` with the
 * run's environment; once booted it says `ready` on a line of its own and waits at the gate, a session
 * lock the test holds, then opens the purchase and prints `held`, or the refusal's code. An exception is
 * left to end the process with its message, which the test reads as a failure.
 */
final class ConcurrentWaitlistAccept
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $entryId  The public id of the place.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $entryId, string $currency, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$entryId, $currency, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and take the seat.
     *
     * @param  string  $entryId  The place's public id.
     * @param  string  $currency  The organization's currency.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the id names nothing.
     */
    public static function run(string $entryId, string $currency, string $gate): void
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
        $reader = $app->make(WaitlistReader::class);
        $entry = $reader->find($entryId) ?? throw new \RuntimeException('No such place.');
        $session = $reader->sessionOf($entry);
        $purchases = $app->make(SessionPurchases::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $purchases->start(new SessionPurchaseAsk($session, null, true, [], 'Sample Waiting', (string) $entry->address, null, [], '192.0.2.'.random_int(20, 200), 0, waitlistEntry: $entry));
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'held');
    }
}
