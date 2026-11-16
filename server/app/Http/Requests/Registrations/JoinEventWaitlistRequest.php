<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;

/**
 * The input of joining an event's waitlist (docs/design.md EVT-31): the seats wanted and, from a caller
 * nobody signed in, the address the place's messages go to. Whether the caller may send the address is the
 * operation's to answer.
 */
#[Describes('The seats wanted, 1 to 9.', field: 'quantity')]
#[InputDefault('quantity', 1)]
#[Describes('The address the place\'s messages go to. Sent by a caller nobody signed in, and refused from one signed in.', field: 'email')]
#[Example(['quantity' => 2, 'email' => 'person@example.org'])]
final class JoinEventWaitlistRequest extends ApiRequest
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
            'email' => ['sometimes', 'string', 'email', 'max:254'],
        ];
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
