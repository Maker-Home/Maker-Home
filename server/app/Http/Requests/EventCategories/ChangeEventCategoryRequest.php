<?php

declare(strict_types=1);

namespace App\Http\Requests\EventCategories;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of renaming a category of event (docs/design.md EVT-29): its new name, and nothing else.
 */
#[Describes('Its new name. The events that name the category show it from now on, a retired category\'s included.', field: 'name')]
#[Example(['name' => 'Another category'])]
final class ChangeEventCategoryRequest extends ApiRequest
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
