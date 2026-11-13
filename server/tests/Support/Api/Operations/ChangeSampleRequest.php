<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

use App\Http\Requests\ApiRequest;

/**
 * The input of changing a sample: a new name.
 */
final class ChangeSampleRequest extends ApiRequest
{
    /**
     * The one field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:100']];
    }

    /**
     * The new name.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }
}
