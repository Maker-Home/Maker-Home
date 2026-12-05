<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of naming an affiliation type for a lower price (docs/design.md MEM-23): its name, and nothing else.
 */
#[Describes('Its name, such as Student: unique among the types, in any case.', field: 'name')]
#[Example(['name' => 'Student'])]
final class CreateAffiliationTypeRequest extends ApiRequest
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
