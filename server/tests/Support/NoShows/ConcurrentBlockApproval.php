<?php

declare(strict_types=1);

namespace Tests\Support\NoShows;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Services\NoShows\RegistrationBlockDecisions;
use App\Services\NoShows\RegistrationBlockRecords;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that approves one block from registering at the same moment as others, for the
 * test of approvals sent together: several run together against the run's database, each booting the
 * application afresh, so their approvals truly meet. Started as `php -r` with the run's environment, it
 * says `ready` on a line of its own and waits at the gate, a session lock the test holds; then approves the
 * block as the admin named, and prints `approved`, or the refusal's code.
 */
final class ConcurrentBlockApproval
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $blockId  The public id of the block.
     * @param  string  $adminId  The public id of the admin who approves it.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $blockId, string $adminId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($blockId, true).', '.var_export($adminId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and approve.
     *
     * @param  string  $blockId  The public id of the block.
     * @param  string  $adminId  The public id of the admin who approves it.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record is not there.
     */
    public static function run(string $blockId, string $adminId, string $gate): void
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
        $admin = $app->make(PersonRepository::class)->find($adminId) ?? throw new \RuntimeException('The admin is not there.');
        $block = $app->make(RegistrationBlockRecords::class)->find($blockId) ?? throw new \RuntimeException('The block is not there.');
        $decisions = $app->make(RegistrationBlockDecisions::class);

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $approved = $decisions->approve($block, ActedBy::person($admin));
        fwrite(STDOUT, $approved instanceof Refusal ? $approved->code->value : 'approved');
    }
}
