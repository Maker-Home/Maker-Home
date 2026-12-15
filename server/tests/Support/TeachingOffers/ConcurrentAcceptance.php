<?php

declare(strict_types=1);

namespace Tests\Support\TeachingOffers;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Services\TeachingOffers\TeachingOfferReader;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\TeachingOffers\TeachingOfferAcceptance;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which an admin accepts an offer to teach at the same moment as another, for the
 * tests of things sent together, or names who teaches a class whole as an admin does. Started as `php -r`
 * with the run's environment; once booted it says
 * `ready` on a line of its own and waits at the gate, a session lock the test holds, then acts and
 * prints `accepted` or `named`, or the refusal's code. An exception is left to end the process with its message,
 * which the test reads as a failure.
 */
final class ConcurrentAcceptance
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $offerId  The offer's public id.
     * @param  string  $startsAt  The start of the class to make, in ISO 8601; empty for an offer for a class.
     * @param  string  $byPersonId  The public id of the admin who accepts it.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $offerId, string $startsAt, string $byPersonId, string $gate): string
    {
        return self::code('run', [$offerId, $startsAt, $byPersonId, $gate]);
    }

    /**
     * The `php -r` code that starts one that names who teaches a class whole, as an admin does.
     *
     * @param  string  $sessionId  The session's public id.
     * @param  list<string>  $personIds  The public ids of who teaches it from now.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function naming(string $sessionId, array $personIds, string $gate): string
    {
        return self::code('runNaming', [$sessionId, implode(',', $personIds), $gate]);
    }

    /**
     * The `php -r` code that calls one of the entry points with its values.
     *
     * @param  string  $entry  The entry point's name.
     * @param  list<string>  $values  Its values.
     */
    private static function code(string $entry, array $values): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::'.$entry.'('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), $values)).');';
    }

    /**
     * Boot the application, wait at the gate and accept.
     *
     * @param  string  $offerId  The offer's public id.
     * @param  string  $startsAt  The start of the class to make; empty for an offer for a class.
     * @param  string  $byPersonId  The public id of the admin who accepts it.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $offerId, string $startsAt, string $byPersonId, string $gate): void
    {
        $app = self::booted();
        $offer = $app->make(TeachingOfferReader::class)->find($offerId) ?? throw new \RuntimeException('No such offer.');
        $by = $app->make(PersonRepository::class)->find($byPersonId) ?? throw new \RuntimeException('No such person.');
        $offers = $app->make(TeachingOffers::class);
        self::waitAtGate($app, $gate);
        $acceptance = $startsAt === ''
            ? new TeachingOfferAcceptance([], null, null, null, false)
            : new TeachingOfferAcceptance(['startsAt'], new \DateTimeImmutable($startsAt), null, null, false);
        $result = $offers->accept($offer, ActedBy::person($by), $acceptance);
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'accepted');
    }

    /**
     * Boot the application, wait at the gate and name who teaches the class whole.
     *
     * @param  string  $sessionId  The session's public id.
     * @param  string  $personIds  The public ids of who teaches it from now, joined by commas.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function runNaming(string $sessionId, string $personIds, string $gate): void
    {
        $app = self::booted();
        $session = $app->make(SessionRepository::class)->find($sessionId) ?? throw new \RuntimeException('No such class.');
        $people = [];
        foreach (explode(',', $personIds) as $personId) {
            $people[] = $app->make(PersonRepository::class)->find($personId) ?? throw new \RuntimeException('No such person.');
        }
        $instructors = $app->make(SessionInstructors::class);
        self::waitAtGate($app, $gate);
        $result = $instructors->set($session, $people);
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'named');
    }

    /**
     * The application booted with every setting at its default and a person acting.
     */
    private static function booted(): Application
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

        return $app;
    }

    /**
     * Say `ready` and wait until the test opens the gate.
     *
     * @param  Application  $app  The application.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    private static function waitAtGate(Application $app, string $gate): void
    {
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
    }
}
