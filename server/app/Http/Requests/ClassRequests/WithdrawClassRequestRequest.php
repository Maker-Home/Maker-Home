<?php

declare(strict_types=1);

namespace App\Http\Requests\ClassRequests;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of withdrawing a class request (docs/design.md EVT-17): an admin's reason for closing another
 * person's request, which that person is told.
 */
#[Describes('Why an admin closes another person\'s request, which that person is told. Needed from an admin, and refused from the person who asked.', field: 'reason')]
final class WithdrawClassRequestRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'reason' => ['sometimes', 'string', 'min:1', 'max:500'],
        ];
    }

    /**
     * The reason; null where none was sent.
     */
    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
