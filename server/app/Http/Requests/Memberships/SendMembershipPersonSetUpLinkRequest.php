<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of sending a person on a plan their link to set up their sign-in again (docs/design.md MEM-2,
 * D273, MEM-21): an email address to give a child added to the plan, or to put in place of theirs where nobody
 * has confirmed it, or nothing, to send to the one they have.
 */
#[Describes('The address to send the link to, which becomes the address the person signs in with: given only to a child added to the plan, where they have none, or in place of one nobody confirmed. Left out, the link goes to the address they have. Refused for an adult, where theirs is confirmed, and for the caller\'s or the payer\'s own. The answer is the same whether or not the address is on file.', field: 'email')]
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
