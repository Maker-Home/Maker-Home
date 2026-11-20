<?php

declare(strict_types=1);

namespace Tests\Support\Areas;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Services\Areas\Areas;
use App\Services\Tools\Tools;
use App\Support\Refusal;
use App\Support\Tools\ToolChange;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own for the test of a tool moved while its area is retired: it boots the application
 * afresh against the run's database, so its transaction truly meets the other's. Started as `php -r` with
 * the run's environment, it does one of two things. `retire` retires an area, moving what is inside it to
 * another as the operation does; once it has listed what moves it says `listed` on a line of its own and
 * waits at the gate, a session lock the test holds, before it moves anything. `moveTool` says `ready` once
 * booted, then moves one tool to another area as changing a tool does. Each prints `done` or the code of
 * its refusal.
 */
final class ConcurrentAreaRetire
{
    /**
     * The `php -r` code that starts one process.
     *
     * @param  string  $act  `retire` or `moveTool`.
     * @param  string  $gate  The session lock a retiring waits at once it has listed what moves.
     * @param  string  $recordId  The area retired, or the tool moved.
     * @param  string  $toId  The area that takes what is inside, or the tool's new area.
     */
    public static function command(string $act, string $gate, string $recordId, string $toId): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\Areas\ConcurrentAreaRetire::run('.var_export($act, true).', '.var_export($gate, true).', '.var_export($recordId, true).', '.var_export($toId, true).');';
    }

    /**
     * Boot the application and do the act.
     *
     * @param  string  $act  `retire` or `moveTool`.
     * @param  string  $gate  The session lock a retiring waits at.
     * @param  string  $recordId  The area retired, or the tool moved.
     * @param  string  $toId  The area that takes what is inside, or the tool's new area.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record is not on file.
     */
    public static function run(string $act, string $gate, string $recordId, string $toId): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $areas = $app->make(Areas::class);
        $tools = $app->make(Tools::class);
        $app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $locks = $app->make(NamedLock::class);
        $connection = $app->make(ConnectionInterface::class);
        if ($act === 'moveTool') {
            $tool = $tools->record($recordId) ?? throw new \RuntimeException('The tool is not on file.');
            fwrite(STDOUT, "ready\n");
            fflush(STDOUT);
            $done = $connection->transaction(static function () use ($areas, $tools, $tool, $toId): object {
                $to = $areas->inUseForUpdate($toId) ?? throw new \RuntimeException('The area is not on file.');

                return $tools->change($tool, new ToolChange(null, true, $to));
            });
        } else {
            $area = $areas->record($recordId) ?? throw new \RuntimeException('The area is not on file.');
            $waitAtGate = static function () use ($locks, $gate): ?Refusal {
                fwrite(STDOUT, "listed\n");
                fflush(STDOUT);
                if (! $locks->takeForSession($gate, 60.0)) {
                    throw new \RuntimeException('The gate did not open.');
                }
                $locks->releaseSession($gate);

                return null;
            };
            $done = $connection->transaction(static function () use ($areas, $area, $toId, $waitAtGate): object {
                $areas->lockTree();
                $moveTo = $areas->inUseForUpdate($toId) ?? throw new \RuntimeException('The area is not on file.');

                return $areas->retire($area, $moveTo, $waitAtGate);
            });
        }
        fwrite(STDOUT, $done instanceof Refusal ? $done->code->value : 'done');
    }
}
