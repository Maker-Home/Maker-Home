<?php

declare(strict_types=1);

namespace App\Http\Requests\SignIn;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of making a personal token (docs/design.md API-18): a name to tell it from others. Its
 * scope and its end are fixed and not chosen.
 */
#[Describes('A name to tell this token from others.', field: 'name')]
final class MakePersonalTokenRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:100'],
        ];
    }

    /**
     * The name.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }
}
