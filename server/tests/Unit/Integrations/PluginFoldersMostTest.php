<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Services\Integrations\PluginFolders;
use App\Support\Contract\AtMost;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/** More plugin folders than the shared bound stop the process when the folders are read (INT-2). */
final class PluginFoldersMostTest extends TestCase
{
    public function test_more_folders_than_the_most_stop_the_read(): void
    {
        $root = sys_get_temp_dir().'/plugins-'.bin2hex(random_bytes(6));
        mkdir($root, 0o700, true);
        $manifest = json_decode((string) file_get_contents(base_path('plugins/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        $place = static function (int $made) use ($root, $manifest): void {
            $name = sprintf('Disk%03d', $made);
            mkdir($root.'/'.$name);
            file_put_contents($root.'/'.$name.'/manifest.json', json_encode([...$manifest, 'name' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        };
        for ($made = 0; $made < AtMost::MOST_IN_RECORD; $made++) {
            $place($made);
        }
        $folders = new PluginFolders([$root], new MemoryLogger);
        $this->assertCount(AtMost::MOST_IN_RECORD, $folders->found());

        $place(AtMost::MOST_IN_RECORD);
        $folders->readAgain();
        $this->expectException(\LogicException::class);
        $folders->found();
    }
}
