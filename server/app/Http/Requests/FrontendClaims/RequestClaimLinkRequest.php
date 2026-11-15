<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendClaims;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of asking for a claim's link to an address of the person's own (docs/design.md MIG-4, W-72,
 * SEC-16): the address typed. Any email address is taken, and the answer never says whether a link went.
 */
#[Describes('An email address of the person\'s own. A link goes to it unless another person signs in with it; the answer is the same either way.', field: 'address')]
#[Example(['address' => 'person@example.org'])]
final class RequestClaimLinkRequest extends ApiRequest
{
    /**
     * The field, as the server's page asks it.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['address' => ['required', 'string', 'email', 'max:320']];
    }

    /**
     * The address typed, trimmed as the page trims it.
     */
    public function address(): string
    {
        return trim((string) $this->validated('address'));
    }
}
