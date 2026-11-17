<?php

declare(strict_types=1);

namespace Tests\Support\Blasts;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\Blasts\Blast;
use App\Services\Blasts\BlastBook;
use App\Services\Blasts\BlastSending;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that acts on one blast's send at the same moment as others, for the tests of acts
 * sent together: several run together against the run's database, each booting the application afresh,
 * so they truly meet. Started as `php -r` with the run's environment, it says `ready` on a line of its own
 * and waits at the gate, a session lock the test holds; then runs the pace of the sends, and prints
 * `ran` or `held` where another run held its lock, or cancels the blast's send and prints its status.
 */
final class ConcurrentBlastAct
{
    /** The act that runs the pace of the sends. */
    public const string RUN = 'run';

    /** The act that cancels the send. */
    public const string CANCEL = 'cancel';

    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $act  The act: {@see self::RUN} or {@see self::CANCEL}.
     * @param  string  $blastId  The public id of the blast.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $act, string $blastId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($act, true).', '.var_export($blastId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $act  The act.
     * @param  string  $blastId  The public id of the blast.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the blast is not there.
     */
    public static function run(string $act, string $blastId, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('scheduledJob:blasts.sendDue')));
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $blasts = $app->make(BlastBook::class);
        $blast = $blasts->find($blastId) ?? throw new \RuntimeException('The blast is not there.');

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        if ($act === self::RUN) {
            fwrite(STDOUT, $app->make(BlastSending::class)->run() === null ? 'held' : 'ran');

            return;
        }
        $canceled = $blasts->cancelSend($blast);
        fwrite(STDOUT, $canceled instanceof Blast ? $canceled->status()->value : $canceled->code->value);
    }
}
