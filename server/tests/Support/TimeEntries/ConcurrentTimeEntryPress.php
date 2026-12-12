<?php

declare(strict_types=1);

namespace Tests\Support\TimeEntries;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Services\TimeEntries\TimeEntries;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which an instructor presses Start class or End class at the same moment as
 * something else, for the tests of things sent together: it boots the application afresh against the
 * run's database, so the press truly meets the other. Started as `php -r` with the run's environment; once
 * booted it says `ready` on a line of its own and waits at the gate, a session lock the test holds, then
 * presses and prints the entry's start and stop as stored after the press, each a Unix timestamp or `-`,
 * joined by a space, or the refusal's code. An exception is left to end the process with its message,
 * which the test reads as a failure.
 */
final class ConcurrentTimeEntryPress
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $press  `start` or `end`.
     * @param  string  $meetingId  The public id of the meeting.
     * @param  string  $personId  The public id of the instructor who presses.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $press, string $meetingId, string $personId, string $currency, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$press, $meetingId, $personId, $currency, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and press.
     *
     * @param  string  $press  `start` or `end`.
     * @param  string  $meetingId  The meeting's public id.
     * @param  string  $personId  The instructor's public id.
     * @param  string  $currency  The organization's currency.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $press, string $meetingId, string $personId, string $currency, string $gate): void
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
        $meeting = (new EventMeeting)->newQuery()->where('public_id', $meetingId)->first() ?? throw new \RuntimeException('No such meeting.');
        $person = (new Person)->newQuery()->where('public_id', $personId)->first() ?? throw new \RuntimeException('No such person.');
        $entries = $app->make(TimeEntries::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $press === 'start' ? $entries->start($meeting, $person) : $entries->end($meeting, $person);
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value
            : ($result->started_at?->getTimestamp() ?? '-').' '.($result->stopped_at?->getTimestamp() ?? '-'));
    }
}
