<?php

declare(strict_types=1);

namespace App\Http\Requests\Plugins;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NotARecord;
use App\Support\Integrations\PickSettingValue;
use App\Support\Integrations\PlainSettingValue;

/**
 * The input of changing a plugin's settings (INT-6): the values, by key, each a plain
 * value, an object for a pick or a map of picks (INT-17), or null. The keys are the plugin's: which ones it takes, and of which type, is checked against
 * its manifest by the operation.
 */
#[Example(['settings' => ['fromName' => 'Sample Workshop']])]
#[NotARecord('settings', 'The keys are the plugin\'s own settings, which its manifest declares: one named like an id field, such as a payment company\'s clientId, holds a value of the outside system and names no record here.')]
#[Describes('The settings to change, by key. Only keys the plugin\'s manifest declares are accepted. A secret is stored encrypted and never shown again.', field: 'settings')]
#[Describes('The settings of type choice or choiceMap to change, by key, each an object or null to clear it. A choice is `{id, name}`, as listPluginSettingChoices gives it. A choice map is an object by the entry keys its setting gives, each an object of its fields, each a choice, true or false, or null for none.', field: 'picks')]
final class ChangePluginSettingsRequest extends ApiRequest
{
    /**
     * The rules of the fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'settings' => ['required_without:picks', 'array'],
            'settings.*' => ['nullable', new PlainSettingValue],
            'picks' => ['sometimes', 'array'],
            'picks.*' => ['nullable', new PickSettingValue],
        ];
    }

    /**
     * The values asked for, by key; a null takes a value away.
     *
     * @return array<string, string|int|float|bool|array<array-key, mixed>|null>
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
        $picks = $this->validated('picks');
        foreach (is_array($picks) ? $picks : [] as $key => $value) {
            if (is_array($value) || $value === null) {
                $values[(string) $key] = $value;
            }
        }

        return $values;
    }

    /**
     * Whether an input key is one the rules declare; everything inside a pick is the manifest's to check,
     * once the plugin is known.
     *
     * @param  string  $inputKey  The key, in dot form.
     * @param  array<array-key, mixed>  $allowedKeys  The rules' keys.
     */
    #[\Override]
    protected function isKnownField(string $inputKey, array $allowedKeys): bool
    {
        return preg_match('/^picks\.[^.]+\./', $inputKey) === 1 || parent::isKnownField($inputKey, $allowedKeys);
    }
}
