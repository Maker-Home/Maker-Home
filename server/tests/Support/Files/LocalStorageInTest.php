<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Enums\Integrations\PluginState;
use App\Services\Files\StoredFiles;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Support\Facades\DB;
use Plugins\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;

/**
 * A store of files for a feature test outside the files part's own: a copy of the local disk plugin under
 * a name of its own, in plugin folders of the test's own, writing to a folder of the test's own, turned on
 * as an admin would and named in the settings.
 */
trait LocalStorageInTest
{
    /** The folder that holds the test's plugin folders. */
    private string $localStorageRoot;

    /**
     * Read plugins from folders of the test's own, from the test's setUp, before it makes anything
     * that reads them.
     */
    protected function useLocalStorageRoot(): void
    {
        $this->localStorageRoot = self::newStorageFolder('plugins');
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->localStorageRoot], $this->app->make(LoggerInterface::class)));
        // The base's setUp may have made the registry already, with the application's own plugin folders,
        // and the store of files that reads it.
        $this->app->forgetInstance(PluginRegistry::class);
        $this->app->forgetInstance(StoredFiles::class);
    }

    /**
     * Place the store and name it in the settings.
     */
    protected function placeLocalStorage(): InstalledPlugin
    {
        $name = 'Disk'.$this->ids->next()->value;
        $root = $this->localStorageRoot;
        $folder = self::newStorageFolder('files');
        mkdir($root.'/'.$name);
        $manifest = json_decode((string) file_get_contents(base_path('plugins/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        file_put_contents($root.'/'.$name.'/manifest.json', json_encode([...$manifest, 'name' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        // The admin's next request reads the folders afresh and finds the one just placed.
        $this->app->make(PluginFolders::class)->readAgain();
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            $installed = $plugin->name() === $name ? $plugin : $installed;
        }
        $this->assertNotNull($installed);
        $administration = $this->app->make(PluginAdministration::class);
        $placed = DB::transaction(function () use ($administration, $installed, $folder): InstalledPlugin {
            $changed = $administration->changeSettings($installed, [LocalDiskStorage::FOLDER_SETTING => $folder]);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);
            $changed = $administration->changeState($changed, PluginState::InUse);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        });
        $this->settings->set(FilesSettings::PLUGIN, $placed->id->value);

        return $placed;
    }

    /**
     * A new folder of the run's own, outside the application's folders.
     *
     * @param  string  $stem  Its name's stem.
     */
    private static function newStorageFolder(string $stem): string
    {
        $folder = sys_get_temp_dir().'/'.$stem.'-'.bin2hex(random_bytes(6));
        mkdir($folder, 0o700, true);

        return (string) realpath($folder);
    }
}
