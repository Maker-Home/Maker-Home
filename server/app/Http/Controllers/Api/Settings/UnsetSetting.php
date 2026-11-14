<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Settings;

use App\Services\Settings\SettingsStore;
use App\Support\SettingDeclaration;

/**
 * Put a system setting back to its default. Its stored value is removed through the audit path, and the
 * setting then reads its declared default, a secret only where its declaration makes it one
 * (docs/design.md OPS-16, R133). A setting with nothing stored is answered the same, and nothing is written.
 * It asks a fresh proof each time, as every change to a setting does.
 */
final readonly class UnsetSetting
{
    /**
     * @param  SettingsStore  $settings  The settings.
     */
    public function __construct(private SettingsStore $settings) {}

    /**
     * Put it back.
     *
     * @param  SettingDeclaration  $settingKey  The setting the path named.
     *
     * @throws \RuntimeException When another writer holds the setting past the wait.
     */
    public function __invoke(SettingDeclaration $settingKey): null
    {
        $this->settings->unset($settingKey);

        return null;
    }
}
