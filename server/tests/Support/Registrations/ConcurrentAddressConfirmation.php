<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\Registrations\Registration;
use App\Services\Registrations\RegistrationAddressConfirmations;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which the button that confirms a registration's address is pressed at the same
 * moment as another press, for the tests of things sent together. Started as `php -r` with the run's
 * environment; once booted it says `ready` on a line of its own and waits at the gate, a session lock the
 * test holds, then presses and prints what the press answered of the account. An exception is left to end
 * the process with its message, which the test reads as a failure.
 */
final class ConcurrentAddressConfirmation
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $registrationId  The public id of the registration.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $registrationId, string $currency, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$registrationId, $currency, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and press.
     *
     * @param  string  $registrationId  The registration's public id.
     * @param  string  $currency  The organization's currency.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the id names nothing.
     */
    public static function run(string $registrationId, string $currency, string $gate): void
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
        $registration = (new Registration)->newQuery()->where('public_id', $registrationId)->first() ?? throw new \RuntimeException('No such registration.');
        $press = $app->make(RegistrationAddressConfirmations::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        fwrite(STDOUT, $press->press($registration)->account->value);
    }
}
