<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of renaming an affiliation type for a lower price (docs/design.md MEM-23), retired or not: its new name.
 */
#[Describes('Its new name: unique among the types, in any case.', field: 'name')]
#[Example(['name' => 'Student'])]
final class ChangeAffiliationTypeRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['name' => AffiliationTypeName::RULES];
    }

    /**
     * The name asked for, its spaces at the ends removed.
     */
    public function name(): string
    {
        return trim((string) $this->validated('name'));
    }
}
