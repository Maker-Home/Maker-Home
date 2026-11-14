<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Settings;

use App\Http\Requests\Settings\SetSettingRequest;
use App\Http\Resources\Settings\Setting;
use App\Services\Settings\SettingsStore;
use App\Support\Refusal;
use App\Support\SettingDeclaration;

/**
 * Set a system setting (docs/design.md OPS-16, SEC-4): its value is replaced. A secret is stored
 * encrypted and never shown again, and a setting once encrypted stays encrypted on every later change.
 * A structured setting is replaced whole here; patchSetting changes only its named parts, against the
 * value as stored now.
 */
final readonly class SetSetting
{
    /**
     * @param  SettingsStore  $settings  The settings.
     */
    public function __construct(private SettingsStore $settings) {}

    /**
     * Set it.
     *
     * @param  SetSettingRequest  $request  The value, and whether to keep it secret.
     * @param  SettingDeclaration  $settingKey  The setting the path named.
     * @return Setting|Refusal A refusal with code `malformed` naming `value` when the value is not of the
     *                         setting's type or not one the setting takes.
     *
     * @throws \JsonException When a structure holds what JSON cannot write.
     */
    public function __invoke(SetSettingRequest $request, SettingDeclaration $settingKey): Setting|Refusal
    {
        $view = $this->settings->set($settingKey, $request->newValue(), $request->keepSecret());

        return $view instanceof Refusal ? $view : Setting::of($view);
    }
}
