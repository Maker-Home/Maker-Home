<?php

declare(strict_types=1);

namespace App\Http\Requests\MembershipPeople;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of sending a person on a plan their link to set up their sign-in again (docs/design.md MEM-2,
 * D273, MEM-21): an email address to give a child added to the plan who was never given one, or nothing, to
 * send to the one they have.
 */
#[Describes('The address to send the link to, which becomes the address the person signs in with: given once, only to a child added to the plan for whom no link was asked before. Left out, the link goes to the address they have. Refused for an adult, once a link was asked for the person, and for the caller\'s or the payer\'s own. A wrong address is corrected by removing the person and adding them again. The answer is the same whether or not the address is on file.', field: 'email')]
#[Example(['email' => 'person@example.org'])]
final class SendMembershipPersonSetUpLinkRequest extends ApiRequest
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
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:254'],
        ];
    }

    /**
     * The email address given; null where none was.
     */
    public function email(): ?string
    {
        $email = $this->validated('email');

        return is_string($email) ? trim($email) : null;
    }
}
