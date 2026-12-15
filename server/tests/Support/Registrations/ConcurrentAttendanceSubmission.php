<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which an instructor submits a session's attendance at the same moment as something
 * else, for the tests of things sent together: it boots the application afresh against the run's database,
 * so the submission truly meets the other. Started as `php -r` with the run's environment; once booted it
 * says `ready` on a line of its own and waits at the gate, a session lock the test holds, then submits and
 * prints `submitted`, or the refusal's code. An exception is left to end the process with its message,
 * which the test reads as a failure.
 */
final class ConcurrentAttendanceSubmission
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $sessionId  The public id of the class.
     * @param  string  $personId  The public id of the person who submits it.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $sessionId, string $personId, string $currency, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$sessionId, $personId, $currency, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and submit.
     *
     * @param  string  $sessionId  The session's public id.
     * @param  string  $personId  The public id of who submits it.
     * @param  string  $currency  The organization's currency.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $sessionId, string $personId, string $currency, string $gate): void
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
        $session = $app->make(SessionRepository::class)->find($sessionId) ?? throw new \RuntimeException('No such event.');
        $person = (new Person)->newQuery()->where('public_id', $personId)->first() ?? throw new \RuntimeException('No such person.');
        $submissions = $app->make(AttendanceSubmissions::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $submissions->submit($session, ActedBy::person($person));
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'submitted');
    }
}
