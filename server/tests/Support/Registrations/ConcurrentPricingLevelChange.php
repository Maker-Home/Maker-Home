<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Integrations\PluginFolders;
use App\Services\Registrations\PricingLevelChanges;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which an admin changes a registration's pricing level at the same moment as others
 * change theirs, for the tests of things sent together: several run together against the run's database, each
 * booting the application afresh, so their changes truly meet. Started as `php -r` with the run's
 * environment; once booted it says `ready` on a line of its own and waits at the gate, a session lock the
 * test holds, then changes the level and prints `changed`, `purchase` where a purchase of the difference was
 * opened, `charged` where the saved method was charged for it, or the refusal's code. Given an amount
 * shown, the registration's person changes it, paying with their saved method; otherwise an admin does. An exception is left to end the process with its message, which the test
 * reads as a failure.
 */
final class ConcurrentPricingLevelChange
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $registrationId  The public id of the registration.
     * @param  string  $levelId  The public id of the level it changes to.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $gate  The session lock to wait at.
     * @param  ?int  $shown  The amount shown to charge the saved method, in minor units; null for an admin's change.
     * @param  ?string  $folders  The test's own plugin folder, which holds the test's payment plugin, for a charge; null for none.
     */
    public static function command(string $registrationId, string $levelId, string $currency, string $gate, ?int $shown = null, ?string $folders = null): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$registrationId, $levelId, $currency, $gate])).', '.var_export($shown, true).', '.var_export($folders, true).');';
    }

    /**
     * Boot the application, wait at the gate and change the level as an admin.
     *
     * @param  string  $registrationId  The registration's public id.
     * @param  string  $levelId  The level's public id.
     * @param  string  $currency  The organization's currency.
     * @param  string  $gate  The session lock to wait at.
     * @param  ?int  $shown  The amount shown to charge the saved method, in minor units; null for an admin's change.
     * @param  ?string  $folders  The test's own plugin folder, for a charge; null for none.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the id names nothing.
     */
    public static function run(string $registrationId, string $levelId, string $currency, string $gate, ?int $shown = null, ?string $folders = null): void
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
        if ($folders !== null) {
            $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        }
        $registration = (new Registration)->newQuery()->where('public_id', $registrationId)->first() ?? throw new \RuntimeException('No such registration.');
        $changes = $app->make(PricingLevelChanges::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $person = $shown === null ? null : (new Person)->newQuery()->whereKey($registration->person_id)->firstOrFail();
        $result = $person === null
            ? $changes->change($registration, $levelId, ActedBy::system(), true, null, '192.0.2.20')
            : $changes->change($registration, $levelId, ActedBy::person($person), false, $person, '192.0.2.20', new Money((int) $shown, $currency));
        fwrite(STDOUT, match (true) {
            $result instanceof Refusal => $result->code->value,
            $result->purchase !== null => 'purchase',
            $result->charge !== null => 'charged',
            default => 'changed',
        });
    }
}
