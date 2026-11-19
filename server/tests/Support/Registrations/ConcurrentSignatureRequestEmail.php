<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Services\Registrations\SignatureRequestEmails;
use App\Support\ActedBy;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclarations;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that presses Email the link for one check-in at the same moment as another press
 * for another person of the same class, for the tests of things sent together. Its clock stands at a moment
 * the test gives, and the class's number of links in an hour is the one the test gives. Started as
 * `php -r` with the run's environment; once booted it says `ready` and waits at the gate, a session lock
 * the test holds, then presses and prints `sent`, or the refusal's code.
 */
final class ConcurrentSignatureRequestEmail
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $checkInId  The public id of the check-in.
     * @param  string  $byId  The public id of the instructor who presses.
     * @param  string  $waiverKey  The key of the agreement the test names as the waiver.
     * @param  int  $perEventPerHour  The class's number of links in an hour.
     * @param  string  $at  The moment its clock stands at, `U.u`.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $checkInId, string $byId, string $waiverKey, int $perEventPerHour, string $at, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', [var_export($checkInId, true), var_export($byId, true), var_export($waiverKey, true), (string) $perEventPerHour, var_export($at, true), var_export($gate, true)]).');';
    }

    /**
     * Boot the application, wait at the gate and press.
     *
     * @param  string  $checkInId  The check-in's public id.
     * @param  string  $byId  The instructor's public id.
     * @param  string  $waiverKey  The key of the waiver.
     * @param  int  $perEventPerHour  The class's number of links in an hour.
     * @param  string  $at  The moment its clock stands at, `U.u`.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, the moment is not one, or an id names nothing.
     */
    public static function run(string $checkInId, string $byId, string $waiverKey, int $perEventPerHour, string $at, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[RegistrationSettings::WAIVER_AGREEMENT] = $waiverKey;
        $settings[RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_EVENT_PER_HOUR] = $perEventPerHour;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $moment = CarbonImmutable::createFromFormat('U.u', $at) ?: throw new \RuntimeException('Not a moment.');
        CarbonImmutable::setTestNow($moment);
        Carbon::setTestNow($moment);
        $checkIn = (new EventCheckIn)->newQuery()->where('public_id', $checkInId)->first() ?? throw new \RuntimeException('No such check-in.');
        $by = (new Person)->newQuery()->where('public_id', $byId)->first() ?? throw new \RuntimeException('No such person.');
        $emails = $app->make(SignatureRequestEmails::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $answer = $emails->send($checkIn, ActedBy::person($by), null);
        fwrite(STDOUT, match (true) {
            $answer instanceof Refusal => $answer->code->value,
            $answer instanceof RefusalResponse => $answer->refusal->code->value,
            default => 'sent',
        });
    }
}
