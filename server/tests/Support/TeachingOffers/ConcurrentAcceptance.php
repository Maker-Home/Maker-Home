<?php

declare(strict_types=1);

namespace Tests\Support\TeachingOffers;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Services\TeachingOffers\TeachingOfferReader;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\TeachingOffers\TeachingOfferAcceptance;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which an admin accepts an offer to teach at the same moment as another, for the
 * tests of things sent together. Started as `php -r` with the run's environment; once booted it says
 * `ready` on a line of its own and waits at the gate, a session lock the test holds, then accepts and
 * prints `accepted`, or the refusal's code. An exception is left to end the process with its message,
 * which the test reads as a failure.
 */
final class ConcurrentAcceptance
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $offerId  The offer's public id.
     * @param  string  $startsAt  The start of the class to make, in ISO 8601.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $offerId, string $startsAt, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$offerId, $startsAt, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and accept.
     *
     * @param  string  $offerId  The offer's public id.
     * @param  string  $startsAt  The start of the class to make.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the id names no offer.
     */
    public static function run(string $offerId, string $startsAt, string $gate): void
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
        $offer = $app->make(TeachingOfferReader::class)->find($offerId) ?? throw new \RuntimeException('No such offer.');
        $offers = $app->make(TeachingOffers::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $answer = $offers->accept($offer, null, new TeachingOfferAcceptance(['startsAt'], new \DateTimeImmutable($startsAt), null, null, false));
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'accepted');
    }
}
