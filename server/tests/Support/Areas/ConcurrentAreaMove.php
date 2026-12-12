<?php

declare(strict_types=1);

namespace Tests\Support\Areas;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Services\Areas\Areas;
use App\Support\Areas\AreaChange;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that moves one area inside another, for the test of two moves at once: two of
 * these run together against the run's database, each booting the application afresh, so their
 * transactions truly meet. Started as `php -r` with the run's environment; once booted it says `ready` on
 * a line of its own and waits at the gate, a session lock the test holds, then moves the area as the
 * operation does, taking the lock on the tree before it locks the parent, and prints `done` or the code
 * of the refusal.
 */
final class ConcurrentAreaMove
{
    /**
     * The `php -r` code that starts one move.
     *
     * @param  string  $gate  The session lock to wait at before moving.
     * @param  string  $areaId  The area that moves.
     * @param  string  $parentId  The area it goes inside.
     */
    public static function command(string $gate, string $areaId, string $parentId): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\Areas\ConcurrentAreaMove::run('.var_export($gate, true).', '.var_export($areaId, true).', '.var_export($parentId, true).');';
    }

    /**
     * Boot the application, wait at the gate and move.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $areaId  The area that moves.
     * @param  string  $parentId  The area it goes inside.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an area is not on file.
     */
    public static function run(string $gate, string $areaId, string $parentId): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $areas = $app->make(Areas::class);
        $area = $areas->record($areaId) ?? throw new \RuntimeException('The area is not on file.');
        $app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $moved = $app->make(ConnectionInterface::class)->transaction(static function () use ($areas, $area, $parentId): object {
            $areas->lockTree();
            $parent = $areas->inUseForUpdate($parentId) ?? throw new \RuntimeException('The parent is not on file.');

            return $areas->change($area, new AreaChange(null, true, $parent, false, null));
        });
        fwrite(STDOUT, $moved instanceof Refusal ? $moved->code->value : 'done');
    }
}
