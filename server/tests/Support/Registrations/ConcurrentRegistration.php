<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Models\Registrations\WalkInCode;
use App\Services\Integrations\PluginFolders;
use App\Services\Registrations\Registrations;
use App\Services\Sessions\SessionRepository;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationAsk;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that registers a person for a session at the same moment as others, as two people
 * pressing at once do, for the tests of things sent together: several run together against the run's
 * database, each booting the application afresh and reading the test's own plugin folders, so their
 * registrations truly meet. Started as `php -r` with the run's environment; once booted it says `ready`
 * on a line of its own and waits at the gate, a session lock the test holds, then registers the person and
 * prints `registered`, or the refusal's code. An exception is left to end the process with its message,
 * which the test reads as a failure.
 */
final class ConcurrentRegistration
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $personId  The public id of the person, who registers and pays for themselves.
     * @param  string  $sessionId  The public id of the session.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     * @param  int  $guestCount  How many guests the person brings.
     * @param  ?string  $walkInCodeId  The public id of the walk-in code they register with, its secret taken as proven; null for none.
     * @param  ?string  $discountCode  The discount code they register with, as typed; null for none.
     * @param  ?string  $registrarId  The public id of another person of the household who registers them; null for the person themselves.
     */
    public static function command(string $personId, string $sessionId, string $currency, string $folders, string $gate, int $guestCount = 0, ?string $walkInCodeId = null, ?string $discountCode = null, ?string $registrarId = null): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$personId, $sessionId, $currency, $folders, $gate])).', '.$guestCount.', '.var_export($walkInCodeId, true).', '.var_export($discountCode, true).', '.var_export($registrarId, true).');';
    }

    /**
     * Boot the application, wait at the gate and register.
     *
     * @param  string  $personId  The person's public id.
     * @param  string  $sessionId  The session's public id.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     * @param  int  $guestCount  How many guests the person brings.
     * @param  ?string  $walkInCodeId  The public id of the walk-in code they register with; null for none.
     * @param  ?string  $discountCode  The discount code they register with, as typed; null for none.
     * @param  ?string  $registrarId  The public id of another person of the household who registers them; null for the person themselves.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $personId, string $sessionId, string $currency, string $folders, string $gate, int $guestCount = 0, ?string $walkInCodeId = null, ?string $discountCode = null, ?string $registrarId = null): void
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
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        $person = (new Person)->newQuery()->where('public_id', $personId)->first() ?? throw new \RuntimeException('No such person.');
        $session = $app->make(SessionRepository::class)->find($sessionId) ?? throw new \RuntimeException('No such event.');
        $code = $walkInCodeId === null ? null : ((new WalkInCode)->newQuery()->where('public_id', $walkInCodeId)->first() ?? throw new \RuntimeException('No such code.'));
        $registrar = $registrarId === null ? $person : ((new Person)->newQuery()->where('public_id', $registrarId)->first() ?? throw new \RuntimeException('No such registrar.'));
        $registrations = $app->make(Registrations::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $registrations->register(new RegistrationAsk($session, $person, [], $registrar, guestCount: $guestCount, walkInCode: $code, discountCode: $discountCode));
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'registered');
    }
}
