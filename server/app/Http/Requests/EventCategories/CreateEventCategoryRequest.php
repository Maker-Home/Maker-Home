<?php

declare(strict_types=1);

namespace App\Http\Requests\EventCategories;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of making a category of event (docs/design.md EVT-29): its name, and nothing else.
 */
#[Describes('Its name, as the organization calls this type of event.', field: 'name')]
#[Example(['name' => 'Sample category'])]
final class CreateEventCategoryRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['name' => EventCategoryName::RULES];
    }

    /**
     * The name asked for.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }
}
