<?php

declare(strict_types=1);

namespace App\Http\Requests\Reports;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;

/**
 * The input of changing a saved view (docs/design.md REP-3): its name, its group, its parameters sent
 * whole, any or all. Only what is sent is changed, and something must be.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[Describes('A new name, its own among the caller\'s views of the report.', field: 'name')]
#[Describes('The key of one of the report\'s columns that is not added up, to group its rows by; null for none.', field: 'groupBy')]
#[Describes('The report\'s own parameters, by name, sent whole.', field: 'parameters')]
final class ChangeSavedViewRequest extends ApiRequest
{
    use ReadsReportParameters;

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', 'max:100'],
            ...self::parameterRules(groupMayBeCleared: true),
        ];
    }

    /**
     * The new name; null to keep it.
     */
    public function name(): ?string
    {
        $name = $this->validated('name');

        return is_string($name) ? $name : null;
    }

    /**
     * Whether the group was sent, null included.
     */
    public function changesGroup(): bool
    {
        return array_key_exists('groupBy', $this->validated());
    }
}
