<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Services\Integrations\PluginFolders;
use App\Support\Integrations\PluginManifest;
use PHPUnit\Framework\TestCase;

/**
 * Every class of every plugin that ships with the server loads (docs/design.md INT-2, INT-12, SEC-25).
 * The registry reads a plugin whose class does not parse as one that does not fit, but PHP stops the
 * whole process, with nothing to catch, for a class that does not keep its interfaces, such as one with
 * a method missing or of another signature. Plugins ship with the server, so such a class is stopped here,
 * before it is committed, and each shipped plugin is read as one that fits.
 */
final class ShippedPluginClassesTest extends TestCase
{
    public function test_every_class_of_every_shipped_plugin_loads_and_each_plugin_fits(): void
    {
        $root = dirname(__DIR__, 3).'/plugins';
        $manifests = glob($root.'/*/manifest.json') ?: [];
        $this->assertNotSame([], $manifests, 'Plugins ship with the server.');
        foreach ($manifests as $file) {
            $folder = dirname($file);
            $name = basename($folder);
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $path) {
                $relative = substr((string) $path, strlen($folder) + 1);
                if (! str_ends_with($relative, '.php') || str_starts_with($relative, 'Tests/')) {
                    continue;
                }
                $class = 'Plugins\\'.$name.'\\'.str_replace('/', '\\', substr($relative, 0, -4));
                $this->assertTrue(class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class), "{$relative} of {$name} declares {$class}.");
            }
            $manifest = PluginManifest::read((string) file_get_contents($file), $name);
            $this->assertNull(PluginFolders::unfit($manifest), "{$name} fits the contracts this server has.");
        }
    }
}
