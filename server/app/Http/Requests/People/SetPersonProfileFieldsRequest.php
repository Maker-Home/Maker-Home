<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\People\AnyProfileFieldValue;
use App\Support\People\ProfileFieldValueToSet;

/**
 * The input of setting a person's values of the fields the organization defines (docs/design.md MEM-13):
 * each value named by its field's key, in its field's type's form, or null to clear it. A value not named
 * stays as it is. The value is held to its field's type where it is set, and an empty string reaches that
 * check as sent.
 */
#[Describes('The values to set, each field named once. A field named twice, a field not in use, and one whose values the caller does not see of the person are each refused as invalidArgument naming it, and nothing is set.', field: 'values')]
#[Describes('The key of a field in use.', field: 'values.*.fieldKey')]
#[Describes('The value in its field\'s type\'s form: a string for text (one line, up to 1,000 characters), a number for a number, a string YYYY-MM-DD for a date, true or false for yes or no, the choice\'s text for one choice, and a list of the choices\' texts for several. A choice the person has now is taken though the field no longer offers it. Null clears it. A value that does not fit the field\'s type is refused as invalidArgument naming it, and nothing is set.', field: 'values.*.value')]
#[Example(['values' => [['fieldKey' => 'pronouns', 'value' => 'they/them'], ['fieldKey' => 'yearsMaking', 'value' => 7.5], ['fieldKey' => 'wantsToTeach', 'value' => true], ['fieldKey' => 'interests', 'value' => ['Wood shop', 'Electronics']], ['fieldKey' => 'hamCallSign', 'value' => null]]])]
final class SetPersonProfileFieldsRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'values' => ['required', 'list', 'min:1', 'max:'.ProfileFieldRules::MOST_VALUES],
            'values.*' => ['array'],
            'values.*.fieldKey' => ['required', 'string', ProfileFieldRules::KEY_PATTERN],
            'values.*.value' => ['present', new AnyProfileFieldValue],
        ];
    }

    /**
     * The values asked for, in the order sent.
     *
     * @return list<ProfileFieldValueToSet>
     */
    public function values(): array
    {
        return ProfileFieldRules::valuesToSet($this, 'values');
    }

    /**
     * The values are held to their fields' types where they are set, so a blank string in one reaches
     * that check as sent.
     *
     * @return list<string>
     */
    #[\Override]
    protected function ownValues(): array
    {
        return ['values'];
    }

    /**
     * Whether an input key is one the rules declare; the items of a list sent as a value are the value's own.
     *
     * @param  string  $inputKey  The key, in dot form.
     * @param  array<array-key, string>  $allowedKeys  The rules' keys.
     */
    #[\Override]
    protected function isKnownField(string $inputKey, array $allowedKeys): bool
    {
        return ProfileFieldRules::isInsideValue($inputKey, 'values') || parent::isKnownField($inputKey, $allowedKeys);
    }
}
