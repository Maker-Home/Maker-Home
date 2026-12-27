<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Services\Integrations\PluginFolders;
use App\Support\Integrations\PluginManifest;
use PHPUnit\Framework\TestCase;

/**
 * A plugin that declares an ability any plugin may declare, and whose class does not implement that ability's
 * interface, does not fit, and is told so in the manifest's plain words rather than stopping the process when it
 * is first asked (INT-4, INT-12).
 */
final class OwnAbilityFitTest extends TestCase
{
    public function test_a_plugin_that_says_it_describes_its_page_and_cannot_does_not_fit(): void
    {
        $root = dirname(__DIR__, 3).'/plugins/Slack';
        $data = json_decode((string) file_get_contents($root.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNull(PluginFolders::unfit(PluginManifest::read(json_encode($data, JSON_THROW_ON_ERROR), 'Slack')), 'As shipped, it fits.');

        $data['abilities'] = [...$data['abilities'], 'describesPage'];
        $unfit = PluginFolders::unfit(PluginManifest::read(json_encode($data, JSON_THROW_ON_ERROR), 'Slack'));

        $this->assertSame('It says it can do something its code cannot (describesPage). Ask its developer for a version that works with this server.', $unfit);
    }
}
