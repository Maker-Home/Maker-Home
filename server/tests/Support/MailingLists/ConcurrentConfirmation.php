<?php

declare(strict_types=1);

namespace Tests\Support\MailingLists;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\MailingLists\ListSubscription;
use App\Services\MailingLists\ListSubscriptions;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that confirms one request to join a mailing list at the same moment as others, for
 * the tests of presses sent together: several run together against the run's database, each booting the
 * application afresh, so their confirmations truly meet. Started as `php -r` with the run's environment, it
 * says `ready` on a line of its own and waits at the gate, a session lock the test holds; then confirms the
 * request and prints the public id of the subscription it was answered with, or the refusal's code.
 */
final class ConcurrentConfirmation
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $requestId  The public id of the request.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $requestId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($requestId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and confirm.
     *
     * @param  string  $requestId  The public id of the request.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the request is not there.
     */
    public static function run(string $requestId, string $gate): void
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
        $subscriptions = $app->make(ListSubscriptions::class);
        $request = $subscriptions->findRequest($requestId) ?? throw new \RuntimeException('The request is not there.');

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $confirmed = $subscriptions->confirm($request);
        fwrite(STDOUT, $confirmed instanceof ListSubscription ? $confirmed->public_id : $confirmed->code->value);
    }
}
