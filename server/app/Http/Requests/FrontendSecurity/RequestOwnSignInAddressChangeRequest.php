<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSecurity;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of asking to change one's own sign-in address (docs/design.md MEM-21, SEC-16): the new
 * address, which must confirm the change from a link sent to it.
 */
#[Describes('The new sign-in address. Nothing changes until the change is confirmed from a link sent to it.', field: 'address')]
#[Example(['address' => 'person@example.org'])]
final class RequestOwnSignInAddressChangeRequest extends ApiRequest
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
            'address' => ['required', 'string', 'email', 'max:254'],
        ];
    }

    /**
     * The new address, as typed.
     */
    public function address(): string
    {
        return (string) $this->validated('address');
    }
}
