<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of suspending a person (MEM-10): why.
 */
#[Example(['reason' => 'Left the shop doors open overnight twice.'])]
#[Describes('Why the person is suspended, as the admin writes it.', field: 'reason')]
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
