<?php

declare(strict_types=1);

namespace Tests\Support\Broadcasts;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\Broadcasts\Broadcast;
use App\Services\Broadcasts\BroadcastRepository;
use App\Services\Broadcasts\BroadcastSending;
use App\Support\SettingDeclarations;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that acts on one broadcast's send at the same moment as others, for the tests of acts
 * sent together: several run together against the run's database, each booting the application afresh,
 * so they truly meet. Started as `php -r` with the run's environment and its clock at the test's moment,
 * it says `ready` on a line of its own and waits at the gate, a session lock the test holds; then runs the
 * pace of the sends, and prints `ran` or `held` where another run held its lock, or cancels the broadcast's
 * send and prints its status.
 */
final class ConcurrentBroadcastAct
{
    /** The act that runs the pace of the sends. */
    public const string RUN = 'run';

    /** The act that cancels the send. */
    public const string CANCEL = 'cancel';

    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $act  The act: {@see self::RUN} or {@see self::CANCEL}.
     * @param  string  $broadcastId  The public id of the broadcast.
     * @param  string  $at  The moment its clock stands at, `U.u`: the test's own.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $act, string $broadcastId, string $at, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$act, $broadcastId, $at, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $act  The act.
     * @param  string  $broadcastId  The public id of the broadcast.
     * @param  string  $at  The moment its clock stands at, `U.u`.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, the moment is not one, or the broadcast is not there.
     */
    public static function run(string $act, string $broadcastId, string $at, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('scheduledJob:broadcasts.sendDue')));
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $moment = CarbonImmutable::createFromFormat('U.u', $at) ?: throw new \RuntimeException('Not a moment.');
        CarbonImmutable::setTestNow($moment);
        Carbon::setTestNow($moment);
        $broadcasts = $app->make(BroadcastRepository::class);
        $broadcast = $broadcasts->find($broadcastId) ?? throw new \RuntimeException('The broadcast is not there.');

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        if ($act === self::RUN) {
            fwrite(STDOUT, $app->make(BroadcastSending::class)->run() === null ? 'held' : 'ran');

            return;
        }
        $canceled = $broadcasts->cancelSend($broadcast);
        fwrite(STDOUT, $canceled instanceof Broadcast ? $canceled->status()->value : $canceled->code->value);
    }
}
