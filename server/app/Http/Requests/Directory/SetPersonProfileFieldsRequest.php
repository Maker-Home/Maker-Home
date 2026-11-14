<?php

declare(strict_types=1);

namespace App\Http\Requests\Directory;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\People\ProfileFieldValueToSet;

/**
 * The input of setting a person's values of the fields the organization defines (docs/design.md MEM-13):
 * each value named by its field's key, as text, or null to clear it. A value not named stays as it is.
 */
#[Describes('The values to set, each field named once. A field named twice, a field not in use, and one whose values the caller does not see of the person are each refused as malformed naming it, and nothing is set.', field: 'values')]
#[Describes('The key of a field in use.', field: 'values.*.fieldKey')]
#[Describes('The value as text; null clears it.', field: 'values.*.value')]
#[Example(['values' => [['fieldKey' => 'skills', 'value' => 'Welding, woodworking'], ['fieldKey' => 'pronouns', 'value' => null]]])]
final class SetPersonProfileFieldsRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'values' => ['required', 'list', 'min:1', 'max:'.ProfileFieldRules::MOST_VALUES],
            'values.*' => ['array'],
            'values.*.fieldKey' => ['required', 'string', ProfileFieldRules::KEY_PATTERN],
            'values.*.value' => ['present', 'nullable', 'string', 'min:1', ProfileFieldRules::VALUE_MAX],
        ];
    }

    /**
     * The values asked for, in the order sent.
     *
     * @return list<ProfileFieldValueToSet>
     */
    public function values(): array
    {
        $sent = $this->validated('values');
        $values = [];
        foreach (is_array($sent) ? $sent : [] as $value) {
            if (is_array($value)) {
                $text = $value['value'] ?? null;
                $values[] = new ProfileFieldValueToSet((string) ($value['fieldKey'] ?? ''), is_string($text) ? $text : null);
            }
        }

        return $values;
    }
}
