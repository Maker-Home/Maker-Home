<?php

declare(strict_types=1);

namespace Tests\Support\Closures;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Enums\Closures\ClosureSessionAction;
use App\Services\Closures\ClosureRepository;
use App\Support\ActedBy;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Closures\ClosureSessionChoice;
use App\Support\Closures\NewClosure;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which an admin declares a closure at the same moment as another, for the tests
 * of things sent together: a closure over the next weeks that cancels some sessions, with an announcement
 * sent nowhere, titled after the sessions it names ({@see title()}). Started as `php -r` with
 * the run's environment; once booted it says `ready` on a line of its own and waits at the gate, a session
 * lock the test holds, then declares and prints `declared`, or the refusal's code. An exception is left to
 * end the process with its message, which the test reads as a failure.
 */
final class ConcurrentClosureDeclaration
{
    /**
     * The title of the announcement of a closure that names these sessions, by which a test finds it.
     *
     * @param  list<string>  $sessionIds  The public ids of the sessions it cancels.
     */
    public static function title(array $sessionIds): string
    {
        return 'Closed '.implode(' ', $sessionIds);
    }

    /**
     * The `php -r` code that starts one.
     *
     * @param  list<string>  $sessionIds  The public ids of the sessions it cancels.
     * @param  string  $adminId  The public id of the person who declares it.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(array $sessionIds, string $adminId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (array|string $value): string => var_export($value, true), [$sessionIds, $adminId, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and declare.
     *
     * @param  list<string>  $sessionIds  The public ids of the sessions it cancels.
     * @param  string  $adminId  The public id of the person who declares it.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the person is not on record.
     */
    public static function run(array $sessionIds, string $adminId, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $admin = $app->make(PersonRepository::class)->find($adminId) ?? throw new \RuntimeException('No such person.');
        $closures = $app->make(ClosureRepository::class);
        $locks = $app->make(NamedLock::class);
        $now = CarbonImmutable::now()->utc();
        $announcement = new AnnouncementWriting(self::title($sessionIds), "The space is closed.\n", null, $now->addDays(20), AnnouncementWebsiteVisibility::SignedIn, [], []);
        $closure = new NewClosure($now->toDateTimeImmutable(), $now->addDays(20)->toDateTimeImmutable(), 'A storm is coming.', $announcement, array_map(static fn (string $sessionId): ClosureSessionChoice => new ClosureSessionChoice($sessionId, ClosureSessionAction::Cancel), $sessionIds));
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $closures->declare($closure, ActedBy::person($admin), static fn (): null => null);
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'declared');
    }
}
