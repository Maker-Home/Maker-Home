<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;

/**
 * The input of suspending a person (docs/design.md MEM-10): why.
 */
final class SuspendPersonRequest extends ApiRequest
{
    /**
     * The reason.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:1', 'max:2000']];
    }

    /**
     * Why, as the admin wrote it.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
