<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Models\Tools\Tool;
use App\Services\Access\ToolSessionAnnouncements;
use App\Services\Access\ToolSessions;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Foundation\Application;
use Psr\Clock\ClockInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\StoppedClock;

/**
 * A process of its own that does one thing that can end or announce the end of a tool session, at the
 * same moment as another, for the tests of the ways an end and its announcing meet (docs/design.md ACC-9): the
 * job that announces the ends of sessions past their limit, on the real clock or on a clock stopped at a
 * moment given; a stop of the session open at a tool being retired; or a stop of the open sessions some
 * keys opened. It boots the application afresh against the run's database, says `ready` on a line of its
 * own and waits at the gate, a session lock the test holds, then acts, and prints how many ends the job
 * announced, or `stopped`.
 */
final class ConcurrentEndedSessionsRun
{
    /**
     * The `php -r` code that runs the job.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  ?string  $at  The moment the job's clock is stopped at, as the API writes one; null for the real clock.
     */
    public static function command(string $gate, ?string $at = null): string
    {
        return self::start(['gate' => $gate, 'act' => 'job', 'at' => $at]);
    }

    /**
     * The `php -r` code that stops the session open at a tool, as retiring the tool does.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $toolId  The tool's public id.
     */
    public static function stopAt(string $gate, string $toolId): string
    {
        return self::start(['gate' => $gate, 'act' => 'stopAt', 'toolId' => $toolId]);
    }

    /**
     * The `php -r` code that stops the open sessions some keys opened, as revoking them does.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  list<int>  $keyIds  The keys, by row key.
     */
    public static function stopOpenedBy(string $gate, array $keyIds): string
    {
        return self::start(['gate' => $gate, 'act' => 'stopOpenedBy', 'keyIds' => $keyIds]);
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $given  What to do, as JSON.
     *
     * @throws \RuntimeException When what to do is not given, or the gate did not open within a minute.
     */
    public static function run(string $given): void
    {
        $what = json_decode($given, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($what) || ! is_string($what['gate'] ?? null) || ! is_string($what['act'] ?? null)) {
            throw new \RuntimeException('Nothing to do.');
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        if (is_string($what['at'] ?? null)) {
            $app->instance(ClockInterface::class, new StoppedClock(new \DateTimeImmutable($what['at'])));
        }
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($what['gate'], 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($what['gate']);
        if ($what['act'] === 'job') {
            fwrite(STDOUT, (string) $app->make(ToolSessionAnnouncements::class)->announceUnended());

            return;
        }
        $sessions = $app->make(ToolSessions::class);
        $app->make(ConnectionResolverInterface::class)->connection()->transaction(static function () use ($what, $sessions): void {
            if ($what['act'] === 'stopAt') {
                $tool = (new Tool)->newQuery()->where('public_id', (string) ($what['toolId'] ?? ''))->firstOrFail();
                $sessions->stopAt($sessions->lockTool($tool));

                return;
            }
            $keys = is_array($what['keyIds'] ?? null) ? $what['keyIds'] : [];
            $sessions->stopOpenedBy(array_values(array_map(static fn (mixed $id): int => is_int($id) ? $id : 0, $keys)));
        });
        fwrite(STDOUT, 'stopped');
    }

    /**
     * The `php -r` code that starts one with what it is to do.
     *
     * @param  array<string, mixed>  $what  What to do, and the gate.
     */
    private static function start(array $what): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export(json_encode($what, JSON_THROW_ON_ERROR), true).');';
    }
}
