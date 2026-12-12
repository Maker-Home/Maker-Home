<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Services\Access\PlaceRequirements;
use App\Services\Certifications\Certifications;
use App\Services\Tools\Tools;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that, at the same moment as another, either deletes a certification or puts it on
 * a tool's list, for the test of the two together: each boots the application afresh against the run's
 * database, says `ready` on a line of its own, waits at the gate, a session lock the test holds, then acts
 * and prints `done` or the refusal's code.
 */
final class ConcurrentRequirement
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $act  `delete` or `require`.
     * @param  string  $certificationId  The public id of the certification.
     * @param  string  $toolId  The public id of the tool.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $act, string $certificationId, string $toolId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($act, true).', '.var_export($certificationId, true).', '.var_export($toolId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $act  `delete` or `require`.
     * @param  string  $certificationId  The public id of the certification.
     * @param  string  $toolId  The public id of the tool.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record is not there.
     */
    public static function run(string $act, string $certificationId, string $toolId, string $gate): void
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
        $certification = $app->make(Certifications::class)->record($certificationId) ?? throw new \RuntimeException('The certification is not there.');
        $tool = $app->make(Tools::class)->record($toolId) ?? throw new \RuntimeException('The tool is not there.');

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $act === 'delete'
            ? $app->make(Certifications::class)->delete($certification)
            : $app->make(PlaceRequirements::class)->setForTool($tool, [$certificationId]);
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'done');
    }
}
