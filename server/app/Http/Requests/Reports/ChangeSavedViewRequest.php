<?php

declare(strict_types=1);

namespace App\Http\Requests\Reports;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NotARecord;

/**
 * The input of changing a saved view (REP-3): its name, its group, its parameters sent whole, its order, and
 * whether it is shared, any or all.
 *
 * Only what is sent is changed, and something must be.
 */
#[Example(['name' => 'Members by plan', 'shared' => true])]
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[Describes('A new name, its own among the caller\'s views of the report.', field: 'name')]
#[Describes('The key of one of the report\'s columns that is not added up, to group its rows by; null for none.', field: 'groupBy')]
#[Describes('The report\'s own parameters, by name, sent whole.', field: 'parameters')]
#[Describes('The order of the report\'s list, one of the orders the report lists; null for the list\'s own.', field: 'sort')]
#[Describes('Whether everyone who may open the report\'s list sees it, to read and not to change.', field: 'shared')]
#[NotARecord('parameters', 'A report\'s parameters narrow its rows as its list\'s filters do, so an id of none or of a record out of reach keeps every row out and is never looked for.')]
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
            'shared' => ['sometimes', 'boolean'],
            ...self::parameterRules(groupMayBeCleared: true),
        ];
    }

    /** The new name; null to keep it. */
    public function name(): ?string
    {
        $name = $this->validated('name');

        return is_string($name) ? $name : null;
    }

    /** Whether the group was sent, null included. */
    public function changesGroup(): bool
    {
        return array_key_exists('groupBy', $this->validated());
    }

    /** Whether the order was sent, null included. */
    public function changesSort(): bool
    {
        return array_key_exists('sort', $this->validated());
    }

    /** Whether it is now shared; null to keep it. */
    public function shared(): ?bool
    {
        $shared = $this->validated('shared');

        return is_bool($shared) ? $shared : null;
    }
}
