<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Registrations\Registration;
use App\Services\Registrations\CheckIns;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that checks a registration in at a meeting at the same moment as another, as two
 * taps on one name at once do, for the tests of things sent together. Started as `php -r` with the run's
 * environment; once booted it says `ready` and waits at the gate, a session lock the test holds, then
 * checks the registration in and prints `checkedIn`, or the refusal's code.
 */
final class ConcurrentCheckIn
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $registrationId  The public id of the registration.
     * @param  string  $meetingId  The public id of the meeting.
     * @param  string  $waiverKey  The key of the agreement the test names as the waiver.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $registrationId, string $meetingId, string $waiverKey, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$registrationId, $meetingId, $waiverKey, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and check in.
     *
     * @param  string  $registrationId  The registration's public id.
     * @param  string  $meetingId  The meeting's public id.
     * @param  string  $waiverKey  The key of the waiver.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $registrationId, string $meetingId, string $waiverKey, string $gate): void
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
        $meeting = (new EventMeeting)->newQuery()->where('public_id', $meetingId)->first() ?? throw new \RuntimeException('No such meeting.');
        $event = (new Event)->newQuery()->whereKey($meeting->event_id)->first() ?? throw new \RuntimeException('No such event.');
        $checkIns = $app->make(CheckIns::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $answer = $checkIns->checkIn($event, $registration, $meeting, false, false);
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'checkedIn');
    }
}
