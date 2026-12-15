<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Registrations\RegistrationMessageWrittenAs;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\RegistrationMessage;
use App\Services\Registrations\RegistrationMessages;
use App\Support\ActedBy;
use App\Support\Api\RefusalResponse;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that writes a message about a registration at the same moment as others, as two people
 * pressing Send at once do (docs/design.md EVT-46): several run together against the run's database, each
 * booting the application afresh, so their messages truly meet. Started as `php -r` with the run's
 * environment; once booted it says `ready` on a line of its own and waits at the gate, a session lock the test
 * holds, then writes as the registration's person and prints `written`, or the refusal's code.
 */
final class ConcurrentRegistrationMessage
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $registrationId  The public id of the registration, whose person writes.
     * @param  int  $perSession  The most messages about the session's registrations in an hour.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $registrationId, int $perSession, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($registrationId, true).', '.$perSession.', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and write.
     *
     * @param  string  $registrationId  The registration's public id.
     * @param  int  $perSession  The most messages about the session's registrations in an hour.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $registrationId, int $perSession, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[RegistrationSettings::MESSAGES_PER_EVENT_PER_HOUR] = $perSession;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $registration = (new Registration)->newQuery()->where('public_id', $registrationId)->first() ?? throw new \RuntimeException('No such registration.');
        $person = (new Person)->newQuery()->whereKey($registration->person_id)->first() ?? throw new \RuntimeException('No such person.');
        $messages = $app->make(RegistrationMessages::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $messages->write($registration, ActedBy::person($person), RegistrationMessageWrittenAs::Student, 'At the same moment.');
        fwrite(STDOUT, $result instanceof RegistrationMessage ? 'written' : ($result instanceof RefusalResponse ? $result->refusal : $result)->code->value);
    }
}
