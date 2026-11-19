<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Registrations\Completions;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that marks a registration completed as an instructor of its class, at the moment a
 * submission of the class's attendance is under way, for the tests of things sent together. Started as
 * `php -r` with the run's environment; once booted it says `ready` and the id of its database session,
 * waits at the gate, a session lock the test holds, then marks the registration and prints `marked`, or
 * the refusal's code.
 */
final class ConcurrentCompletion
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $registrationId  The public id of the registration.
     * @param  string  $personId  The public id of the instructor who marks it.
     * @param  string  $waiverKey  The key of the agreement the test names as the waiver.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $registrationId, string $personId, string $waiverKey, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$registrationId, $personId, $waiverKey, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and mark the registration completed.
     *
     * @param  string  $registrationId  The registration's public id.
     * @param  string  $personId  The instructor's public id.
     * @param  string  $waiverKey  The key of the waiver.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $registrationId, string $personId, string $waiverKey, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[RegistrationSettings::WAIVER_AGREEMENT] = $waiverKey;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $registration = (new Registration)->newQuery()->where('public_id', $registrationId)->first() ?? throw new \RuntimeException('No such registration.');
        $by = (new Person)->newQuery()->where('public_id', $personId)->first() ?? throw new \RuntimeException('No such person.');
        $completions = $app->make(Completions::class);
        $locks = $app->make(NamedLock::class);
        $session = DB::selectOne('SELECT pg_backend_pid() AS pid');
        fwrite(STDOUT, 'ready '.(is_object($session) && is_int($session->pid ?? null) ? $session->pid : 0)."\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $answer = $completions->set($registration, null, ActedBy::person($by), false);
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'marked');
    }
}
