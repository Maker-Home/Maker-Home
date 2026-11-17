<?php

declare(strict_types=1);

namespace Tests\Support\IdentityChecks;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\IdentityChecks\IdentityDocumentKeep;
use App\Models\Files\StoredFile;
use App\Models\IdentityChecks\IdentityCheck;
use App\Services\IdentityChecks\IdentityDocumentImages;
use App\Services\Integrations\PluginFolders;
use App\Support\Files\FilesSettings;
use App\Support\IdentityChecks\IdentityCheckSettings;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that keeps an image of an identity document at the same moment as another, for the
 * tests of images sent together: each boots the application afresh against the run's database and the
 * test's store of files, with images kept. Once booted, and once it has read the check it names, it says
 * `ready` on a line of its own and waits at the gate, a session lock the test holds, then keeps a JPEG
 * image whose bytes begin with a mark it is given, and prints `kept` or the refusal's code on one line.
 */
final class ConcurrentIdentityImageWrite
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $checkId  The check's public id.
     * @param  string  $mark  The mark its image's bytes carry.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $pluginRoot  The folder the test's store of files is read from.
     * @param  string  $storagePluginId  The id of the store of files in use.
     */
    public static function command(string $checkId, string $mark, string $gate, string $pluginRoot, string $storagePluginId): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$checkId, $mark, $gate, $pluginRoot, $storagePluginId])).');';
    }

    /**
     * Boot the application, read the check, wait at the gate and keep the image.
     *
     * @param  string  $checkId  The check's public id.
     * @param  string  $mark  The mark its image's bytes carry.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $pluginRoot  The folder the test's store of files is read from.
     * @param  string  $storagePluginId  The id of the store of files in use.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the check is not there.
     */
    public static function run(string $checkId, string $mark, string $gate, string $pluginRoot, string $storagePluginId): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[FilesSettings::PLUGIN] = $storagePluginId;
        $settings[IdentityCheckSettings::DOCUMENT_KEEP] = IdentityDocumentKeep::Image->value;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(PluginFolders::class, new PluginFolders([$pluginRoot], $app->make(LoggerInterface::class)));
        $check = (new IdentityCheck)->newQuery()->where('public_id', $checkId)->first() ?? throw new \RuntimeException('No such check.');
        $images = $app->make(IdentityDocumentImages::class);

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $image = new \SplTempFileObject;
        $image->fwrite("\xFF\xD8\xFF\xE0".$mark.random_bytes(400));
        $image->rewind();
        $kept = $images->set($check, $image);
        fwrite(STDOUT, $kept instanceof StoredFile ? 'kept' : ($kept instanceof Refusal ? $kept->code->value : $kept->reason->value));
    }
}
