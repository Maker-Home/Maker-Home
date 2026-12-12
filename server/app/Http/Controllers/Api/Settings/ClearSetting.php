<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Settings;

use App\Http\Resources\Settings\Setting;
use App\Services\Settings\SettingsStore;
use App\Support\Refusal;
use App\Support\SettingDeclaration;

/**
 * Put a system setting back to its default. Its stored value is removed through the audit path, and the
 * setting then reads its declared default, a secret only where its declaration makes it one
 * (docs/design.md OPS-16, R133). A setting with nothing stored is answered the same, and nothing is written.
 * It asks a standing reauthentication, as every change to a setting does. A setting kept by key is never
 * removed whole, which would leave it empty between two steps and take back a change made meanwhile
 * (R244): it is emptied in place with changeSetting. The setting is answered as its read now gives it, with
 * its new tag (API-26).
 */
final readonly class ClearSetting
{
    /**
     * @param  SettingsStore  $settings  The settings.
     */
    public function __construct(private SettingsStore $settings) {}

    /**
     * Put it back.
     *
     * @param  SettingDeclaration  $settingKey  The setting the path named.
     * @return Setting|Refusal The setting as it now reads; a refusal with code `keyedSetting` for a setting kept by key, or
     *                         `invalidArgument` naming `value` where the setting's check refuses its default now.
     *
     * @throws \RuntimeException When another writer holds the setting past the wait.
     */
    public function __invoke(SettingDeclaration $settingKey): Setting|Refusal
    {
        $unset = $this->settings->unset($settingKey);

        return $unset instanceof Refusal ? $unset : Setting::of($this->settings->view($settingKey));
    }
}
