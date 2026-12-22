<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\Permission;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Services\Integrations\PluginDependents;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;

/**
 * What readSystemStatus answers of the plugins (docs/design.md ADM-17, INT-12, INT-15): how many plugins
 * in use are handed to nothing, one whose folder is missing among them, and how many settings send work
 * to a plugin that cannot take it, counted as `mh plugins waiting` counts them. The run keeps what every
 * other test left, so each count is read before and after.
 */
final class SystemStatusPluginsTest extends IntegrationsTestCase
{
    public function test_a_plugin_in_use_whose_folder_is_missing_and_a_setting_naming_a_plugin_that_cannot_take_its_work_are_counted(): void
    {
        [, $as] = $this->person([Permission::SystemJobView, Permission::SystemScheduledJobView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);
        $before = $this->callOperation('GET', '/api/v1/systemStatus', headers: $as);
        $removed = $this->enable($this->placePlugin());
        $folder = $this->folders->root.'/'.$removed->name();
        foreach (array_diff(scandir($folder) ?: [], ['.', '..']) as $file) {
            unlink($folder.'/'.$file);
        }
        rmdir($folder);
        $this->placePlugin();
        $setting = 'sample'.$this->ids->next()->value;
        $this->app->make(SettingDeclarations::class)->declare(new SettingDeclaration($setting, SettingType::Text, 'gone'), SettingGroup::SysSettings);
        $this->app->make(PluginDependents::class)->choosingSetting($setting, PluginDependents::ofText(static fn (string $value): ?string => $value === 'gone' ? 'The plugin it names is not in use.' : null));

        $after = $this->callOperation('GET', '/api/v1/systemStatus', headers: $as);
        [, $output] = $this->runCommand('mh:plugins:waiting');

        $after->assertStatus(200);
        $this->assertSame((int) $before->json('plugins.waitingCount') + 1, $after->json('plugins.waitingCount'));
        $this->assertSame((int) $before->json('plugins.settingsWaitingCount') + 1, $after->json('plugins.settingsWaitingCount'));
        $this->assertStringContainsString($removed->name().' (inUse): Its folder is missing', $output);
        $this->assertStringContainsString('The setting '.$setting.': The plugin it names is not in use.', $output);
    }
}
