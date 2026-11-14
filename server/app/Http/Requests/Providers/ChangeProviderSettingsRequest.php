<?php

declare(strict_types=1);

namespace App\Http\Requests\Providers;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Integrations\PlainSettingValue;

/**
 * The input of changing a provider's settings (docs/design.md INT-6): the values, by key, each a plain
 * value or null. The keys are the provider's: which ones it takes, and of which type, is checked against
 * its manifest by the operation.
 */
#[Describes('The settings to change, by key. Only keys the provider\'s manifest declares are accepted. A secret is stored encrypted and never shown again.', field: 'settings')]
final class ChangeProviderSettingsRequest extends ApiRequest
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
