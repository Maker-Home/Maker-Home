<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Integrations\PluginFolders;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\Payments\PaymentsQueue;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that cancels a registration as its person does, at the same moment as others, as
 * the same press sent twice at once is, for the tests of things sent together: several run together
 * against the run's database, each booting the application afresh and reading the test's own plugin
 * folders, so their cancels truly meet. Started as `php -r` with the run's environment; once booted it
 * says `ready` on a line of its own and waits at the gate, a session lock the test holds, then cancels and
 * prints `canceled`, or the refusal's code. An exception is left to end the process with its message,
 * which the test reads as a failure.
 */
final class ConcurrentRegistrationCancel
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $registrationId  The public id of the registration.
     * @param  string  $personId  The public id of its person, who cancels it.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $waiverId  The id of the document the test names as the waiver.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $queue  The test's own queue of calls to a payment company, which a refund's job goes on.
     */
    public static function command(string $registrationId, string $personId, string $currency, string $waiverId, string $folders, string $gate, string $queue): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$registrationId, $personId, $currency, $waiverId, $folders, $gate, $queue])).');';
    }

    /**
     * Boot the application, wait at the gate and cancel.
     *
     * @param  string  $registrationId  The registration's public id.
     * @param  string  $personId  Its person's public id.
     * @param  string  $currency  The organization's currency.
     * @param  string  $waiverId  The id of the waiver.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $queue  The test's own queue of calls to a payment company.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $registrationId, string $personId, string $currency, string $waiverId, string $folders, string $gate, string $queue): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[SystemSettings::ORGANIZATION_CURRENCY] = $currency;
        $settings[RegistrationSettings::WAIVER_AGREEMENT] = $waiverId;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person($personId)));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        $app->instance(PaymentsQueue::class, new PaymentsQueue($queue));
        $person = (new Person)->newQuery()->where('public_id', $personId)->first() ?? throw new \RuntimeException('No such person.');
        $registration = (new Registration)->newQuery()->where('public_id', $registrationId)->first() ?? throw new \RuntimeException('No such registration.');
        $registrations = $app->make(Registrations::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $answer = $registrations->cancel($registration, ActedBy::person($person), false, 'Canceled twice at once.');
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'canceled');
    }
}
