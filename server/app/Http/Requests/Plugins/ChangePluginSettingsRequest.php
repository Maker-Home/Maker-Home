<?php

declare(strict_types=1);

namespace App\Http\Requests\Plugins;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\NotARecord;
use App\Support\Integrations\PlainSettingValue;

/**
 * The input of changing a plugin's settings (docs/design.md INT-6): the values, by key, each a plain
 * value or null. The keys are the plugin's: which ones it takes, and of which type, is checked against
 * its manifest by the operation.
 */
#[NotARecord('settings', 'The keys are the plugin\'s own settings, which its manifest declares: one named like an id field, such as a payment company\'s clientId, holds a value of the outside system and names no record here.')]
#[Describes('The settings to change, by key. Only keys the plugin\'s manifest declares are accepted. A secret is stored encrypted and never shown again.', field: 'settings')]
final class ChangePluginSettingsRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'settings' => ['required', 'array'],
            'settings.*' => ['nullable', new PlainSettingValue],
        ];
    }

    /**
     * The values asked for, by key; a null takes a value away.
     *
     * @return array<string, string|int|float|bool|null>
     */
    public function values(): array
    {
        $values = [];
        $settings = $this->validated('settings');
        foreach (is_array($settings) ? $settings : [] as $key => $value) {
            if (is_string($value) || is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $values[(string) $key] = $value;
            }
        }

        return $values;
    }
}
