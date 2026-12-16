<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionWaitlistEntries;

use App\Http\Requests\ApiRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\PartOf;

/**
 * The input of joining a session's waitlist (docs/design.md EVT-31): the seats wanted and, from a caller
 * nobody signed in, the address the place's messages go to. Whether the caller may send the address is the
 * operation's to answer.
 */
#[Describes('The seats wanted, 1 to 9.', field: 'quantity')]
#[InputDefault('quantity', 1)]
#[Describes('The address the place\'s messages go to. Sent by a caller nobody signed in, and refused from one signed in.', field: 'email')]
#[Describes('The pricing level waited for, by its id, where the session limits its seats by numbers on its levels: it then has a list for each level with a number, and none of its own (EVT-31). Needed there, or the call is refused with invalidArgument; a level it does not offer is refused with unknownReference, and one with no number, or with seats left, with sessionNotFull. Left out where the session limits its seats by its own number: the level is chosen as the offered seat is taken.', field: 'pricingLevelId')]
#[Example(['quantity' => 2, 'email' => 'person@example.org'])]
#[PartOf('pricingLevelId', 'sessionId')]
final class JoinSessionWaitlistRequest extends ApiRequest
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
            'quantity' => ['sometimes', 'integer:strict', 'min:1', 'max:9'],
            'pricingLevelId' => ['sometimes', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            'email' => ['sometimes', 'string', 'email', 'max:254'],
        ];
    }

    /**
     * The pricing level waited for; null where none was sent.
     */
    public function pricingLevelId(): ?string
    {
        $id = $this->validated('pricingLevelId');

        return is_string($id) ? $id : null;
    }

    /**
     * The seats wanted: 1 where none was sent.
     */
    public function quantity(): int
    {
        $quantity = $this->validated('quantity');

        return is_int($quantity) ? $quantity : 1;
    }

    /**
     * The address typed; null where none was sent.
     */
    public function email(): ?string
    {
        $email = $this->validated('email');

        return is_string($email) ? $email : null;
    }
}
