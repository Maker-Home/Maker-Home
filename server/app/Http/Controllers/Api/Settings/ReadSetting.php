<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Settings;

use App\Http\Resources\Settings\Setting;
use App\Services\Settings\SettingsStore;
use App\Support\SettingDeclaration;

/**
 * Read one system setting (docs/design.md OPS-16, SEC-4): its value in force, read from the table now. A
 * secret shows only whether it is set.
 */
final readonly class ReadSetting
{
    /**
     * @param  SettingsStore  $settings  The settings.
     */
    public function __construct(private SettingsStore $settings) {}

    /**
     * The setting.
     *
     * @param  SettingDeclaration  $settingKey  The setting the path named.
     */
    public function __invoke(SettingDeclaration $settingKey): Setting
    {
        return Setting::of($this->settings->view($settingKey));
    }
}
