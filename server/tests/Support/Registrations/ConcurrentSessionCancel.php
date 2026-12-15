<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledSession;
use App\Services\Integrations\PluginFolders;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Payments\PaymentsQueue;
use App\Support\PublicId;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that runs the listener on a canceled session's hook at the same moment as others, as
 * a hook delivered twice to two workers at once is, for the tests of things sent together: several run
 * together against the run's database, each booting the application afresh and reading the test's own
 * plugin folders, so their cancels truly meet. Started as `php -r` with the run's environment; once booted
 * it says `ready` on a line of its own and waits at the gate, a session lock the test holds, then runs the
 * listener as the system with no person behind the cancel, and prints `done`. An exception is left to end
 * the process with its message, which the test reads as a failure.
 */
final class ConcurrentSessionCancel
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $hookId  The public id of the hook delivered.
     * @param  string  $sessionId  The public id of the session, canceled.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $queue  The test's own queue of calls to a payment company, which the refund's job goes on.
     */
    public static function command(string $hookId, string $sessionId, string $currency, string $folders, string $gate, string $queue): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$hookId, $sessionId, $currency, $folders, $gate, $queue])).');';
    }

    /**
     * Boot the application, wait at the gate and run the listener.
     *
     * @param  string  $hookId  The hook's public id.
     * @param  string  $sessionId  The session's public id.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $queue  The test's own queue of calls to a payment company.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the hook's id is not one.
     */
    public static function run(string $hookId, string $sessionId, string $currency, string $folders, string $gate, string $queue): void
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
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:hooks')));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        $app->instance(PaymentsQueue::class, new PaymentsQueue($queue));
        $listener = $app->make(CancelRegistrationsOfCanceledSession::class);
        $id = PublicId::fromText($hookId);
        if (! $id instanceof PublicId) {
            throw new \RuntimeException('The hook\'s id is not one.');
        }
        $hook = new HookAnnouncement($id, HookName::SessionCanceled, HookAnnouncement::VERSION, $app->make(ClockInterface::class)->now(), ['sessionId' => $sessionId], [], [], null, null, null);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $listener->handle($hook);
        fwrite(STDOUT, 'done');
    }
}
