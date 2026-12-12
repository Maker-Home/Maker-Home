<?php

declare(strict_types=1);

namespace Tests\Support\SignIn;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\SettingDeclarations;
use App\Support\SignIn\ExchangedLink;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\Stubs\SinglePurposeLinkTypes;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that exchanges one single-purpose link's secret at the same moment as others, for
 * the tests of exchanges sent together: several run together against the run's database, each booting the
 * application afresh, so their exchanges truly meet. Started as `php -r` with the run's environment, it
 * registers the stand-in a test registers, a pay link whose case is a person and goes to that person and
 * stands; says `ready` on a line of its own and waits at the gate, a session lock the test holds; then
 * exchanges the secret and prints `exchanged`, or the refusal's code.
 */
final class ConcurrentLinkExchange
{
    /** The address the exchange says it came from. */
    private const string CALLER_ADDRESS = '198.51.100.7';

    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $secret  The link's secret.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(#[\SensitiveParameter] string $secret, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($secret, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, register the stand-in, wait at the gate and exchange.
     *
     * @param  string  $secret  The link's secret.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    public static function run(#[\SensitiveParameter] string $secret, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $people = $app->make(PersonRepository::class);
        // The recovery part registers its own cases at boot; the stand-in takes their place.
        $app->instance(LinkSubjects::class, new LinkSubjects);
        $app->instance(SinglePurposeLinkTypes::class, new SinglePurposeLinkTypes);
        $app->forgetInstance(SinglePurposeLinkService::class);
        $app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::RecoveryCase, static function (string $id) use ($people): ?LinkSubject {
            $person = $people->find($id);

            return $person === null ? null : new LinkSubject($person, $person);
        });
        $app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::PayOverdue, static fn (string $id): bool => true);
        $links = $app->make(SinglePurposeLinkService::class);

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $exchanged = $links->exchange($secret, self::CALLER_ADDRESS);
        fwrite(STDOUT, $exchanged instanceof ExchangedLink ? 'exchanged' : $exchanged->code->value);
    }
}
