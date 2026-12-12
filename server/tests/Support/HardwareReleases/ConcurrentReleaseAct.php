<?php

declare(strict_types=1);

namespace Tests\Support\HardwareReleases;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HardwareType;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Services\HardwareReleases\HardwareReleaseOrders;
use App\Services\HardwareReleases\HardwareReleases;
use App\Services\Integrations\PluginFolders;
use App\Support\ActedBy;
use App\Support\Files\FilesSettings;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that acts on a release or on an order for one, for the tests of two acts at once
 * (docs/design.md HW-15, API-28): two of these run together against the run's database, each booting the
 * application afresh, so their transactions truly meet. Started as `php -r` with the run's environment and
 * what it acts on as JSON; it reads files from the test's own storage folder through the plugin the test
 * placed. Once booted it says `ready` on a line of its own and waits at the gate, a session lock the test
 * holds, then acts and prints what came of it: `done` for an order made or a release removed, `made ` and
 * the release's id for an upload kept or answered with the one on file, and otherwise the code of the
 * refusal.
 */
final class ConcurrentReleaseAct
{
    /** Order a piece to run a release: `hardwareId`, `releaseId` and `personId`. */
    public const string ORDER = 'order';

    /** Remove a release: `releaseId`. */
    public const string REMOVE = 'remove';

    /** Upload a reader's release: `version`, `programFile` and `personId`. */
    public const string UPLOAD = 'upload';

    /**
     * The `php -r` code that starts one act.
     *
     * @param  string  $gate  The session lock to wait at before acting.
     * @param  string  $act  One of this class's acts.
     * @param  array<string, string>  $subject  What it acts on, with `pluginsRoot` and `pluginId`, the test's storage.
     *
     * @throws \JsonException When the subject cannot be written as JSON.
     */
    public static function command(string $gate, string $act, array $subject): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\HardwareReleases\ConcurrentReleaseAct::run('.var_export($gate, true).', '.var_export($act, true).', '.var_export(json_encode($subject, JSON_THROW_ON_ERROR), true).');';
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $act  One of this class's acts.
     * @param  string  $subject  What it acts on, as JSON.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or what it names is not on file.
     * @throws \JsonException When the subject is not JSON.
     */
    public static function run(string $gate, string $act, string $subject): void
    {
        /** @var array<string, string> $on */
        $on = json_decode($subject, true, 4, JSON_THROW_ON_ERROR);
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $values = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $values[FilesSettings::PLUGIN] = $on['pluginId'];
        $app->instance(SettingsReader::class, new StaticSettings($values));
        $app->instance(PluginFolders::class, new PluginFolders([$on['pluginsRoot']], $app->make(LoggerInterface::class)));
        $app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $person = isset($on['personId']) ? (new Person)->newQuery()->where('public_id', $on['personId'])->first() : null;
        $releases = $app->make(HardwareReleases::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        if ($act === self::REMOVE) {
            $removed = $releases->remove($releases->find($on['releaseId']) ?? throw new \RuntimeException('The release is not on file.'));
            fwrite(STDOUT, $removed instanceof Refusal ? $removed->code->value : 'done');

            return;
        }
        if ($person === null) {
            throw new \RuntimeException('The person is not on file.');
        }
        if ($act === self::ORDER) {
            $piece = (new Hardware)->newQuery()->where('public_id', $on['hardwareId'])->first() ?? throw new \RuntimeException('The piece is not on file.');
            $ordered = $app->make(HardwareReleaseOrders::class)->order($piece, $on['releaseId'], null, ActedBy::person($person));
            fwrite(STDOUT, $ordered instanceof Refusal ? $ordered->code->value : 'done');

            return;
        }
        $kept = $releases->add(HardwareType::Reader, $on['version'], new \SplFileObject($on['programFile'], 'rb'), ActedBy::person($person));
        fwrite(STDOUT, is_array($kept) ? 'made '.$kept[0]->public_id : ($kept instanceof Refusal ? $kept->code->value : 'fileRefused'));
    }
}
