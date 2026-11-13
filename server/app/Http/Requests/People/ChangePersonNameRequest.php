<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;

/**
 * The input of correcting a person's name (docs/design.md MEM-1): the name as one text.
 */
final class ChangePersonNameRequest extends ApiRequest
{
    /**
     * The name.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'min:1', 'max:200']];
    }

    /**
     * The name.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }
}
