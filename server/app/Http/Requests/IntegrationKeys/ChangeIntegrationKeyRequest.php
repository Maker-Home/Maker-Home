<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\IntegrationKeys\IntegrationKeyFields;
use Illuminate\Validation\Validator;

/**
 * The input of changing an integration key (INT-14): its name, or how often it is expected
 * to call, null for no expectation. Only the fields sent are changed, and at least one is sent. A key's
 * permissions are not changed: a key with other permissions is a new key.
 *
 * Laravel's rules other than `required` pass an empty string by, so a name sent empty is refused by a
 * check of its own after them.
 */
#[Example(['name' => 'Front door reader', 'heartbeatIntervalSeconds' => 60])]
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed. A key\'s permissions are not changed. A key with other permissions is a new key.')]
#[Describes('What the key is called; a key always has a name.', field: 'name', checkedBeyondRules: true)]
#[Describes('Its pace: how often, in seconds, the key is expected to call; null for no pace.', field: 'heartbeatIntervalSeconds')]
final class ChangeIntegrationKeyRequest extends ApiRequest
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
            'name' => ['sometimes', 'string', 'min:1', 'max:'.IntegrationKeyFields::NAME_LENGTH],
            'heartbeatIntervalSeconds' => ['sometimes', 'nullable', 'integer:strict', 'min:'.IntegrationKeyFields::FEWEST_EXPECTED_SECONDS, 'max:'.IntegrationKeyFields::MOST_EXPECTED_SECONDS],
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
                $validator->errors()->add('name', 'A key has a name.');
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

    /**
     * Whether the expectation was sent, a null included.
     */
    public function changesExpectation(): bool
    {
        return array_key_exists('heartbeatIntervalSeconds', $this->validated());
    }

    /**
     * The new expectation, when sent; null for none.
     */
    public function heartbeatIntervalSeconds(): ?int
    {
        $seconds = $this->validated('heartbeatIntervalSeconds');

        return is_int($seconds) ? $seconds : null;
    }
}
