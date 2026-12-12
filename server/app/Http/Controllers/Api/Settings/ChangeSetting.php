<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Settings;

use App\Http\Requests\Settings\ChangeSettingRequest;
use App\Http\Resources\Settings\Setting;
use App\Services\Settings\SettingsStore;
use App\Support\Refusal;
use App\Support\SettingDeclaration;

/**
 * Change a structured setting in place (docs/design.md OPS-16): the named parts change and the rest is
 * left as it is, applied to the value as stored now, so a caller holding an older copy cannot overwrite
 * what was changed since.
 */
final readonly class ChangeSetting
{
    /**
     * @param  SettingsStore  $settings  The settings.
     */
    public function __construct(private SettingsStore $settings) {}

    /**
     * Change it.
     *
     * @param  ChangeSettingRequest  $request  The parts to change.
     * @param  SettingDeclaration  $settingKey  The setting the path named.
     * @return Setting|Refusal A refusal with code `notStructured` for a setting that is a single value, or
     *                         `invalidArgument` naming `patch` when the setting does not take the result.
     *
     * @throws \JsonException When a structure holds what JSON cannot write.
     */
    public function __invoke(ChangeSettingRequest $request, SettingDeclaration $settingKey): Setting|Refusal
    {
        $view = $this->settings->patch($settingKey, $request->changes());

        return $view instanceof Refusal ? $view : Setting::of($view);
    }
}
