<?php

declare(strict_types=1);

namespace App\Http\Requests\MailingLists;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of asking for an address to join a mailing list (docs/design.md MSG-3, SEC-14): the address,
 * as typed.
 */
#[Describes('The email address to send the list to. Its owner is sent an email that asks them to confirm, and it is on the list only once they do. The answer is the same whatever the address, and each address is limited in how often it is asked for.', field: 'address')]
#[Example(['address' => 'someone@example.org'])]
final class RequestListSubscriptionRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['address' => ['required', 'string', 'email', 'max:320']];
    }

    /**
     * The address, as typed.
     */
    public function address(): string
    {
        return (string) $this->validated('address');
    }
}
