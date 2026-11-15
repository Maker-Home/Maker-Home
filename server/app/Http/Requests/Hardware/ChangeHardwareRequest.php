<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Hardware\HardwareFields;
use Illuminate\Validation\Validator;

/**
 * The input of changing a piece of hardware (docs/design.md D38): its name. Only the fields sent are
 * changed, and at least one is sent. Its kind is not changed.
 *
 * Laravel's rules other than `required` pass an empty string by, so a name sent empty is refused by a
 * check of its own after them.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed. A piece\'s kind is not changed.')]
#[Describes('What the hardware is called; a piece always has a name.', field: 'name', checkedBeyondRules: true)]
final class ChangeHardwareRequest extends ApiRequest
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
            'name' => ['sometimes', 'string', 'min:1', 'max:'.HardwareFields::NAME_LENGTH],
        ];
    }

    /**
     * The checks the rules cannot state: a name sent is not empty.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['name' => function (Validator $validator): void {
            if ($this->input('name') === '') {
                $validator->errors()->add('name', 'A piece of hardware has a name.');
            }
        }];
    }

    /**
     * The new name; null when not sent.
     */
    public function name(): ?string
    {
        $name = $this->validated('name');

        return is_string($name) ? $name : null;
    }
}
