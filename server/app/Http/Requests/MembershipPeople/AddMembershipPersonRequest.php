<?php

declare(strict_types=1);

namespace App\Http\Requests\MembershipPeople;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\People\PersonFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Memberships\PlanPersonAsk;

/**
 * The input of adding a person to a plan (docs/design.md MEM-2, MEM-13, D271): their legal name, one line of
 * free text, their email address, and the age group they are added in. Whether the age group starts a band as the bands are
 * set now, and whether an adult was given an email, are the operation's to answer.
 */
#[Describes('The person\'s legal name, as their government ID shows it, in one field. It becomes their legal name when they are added or accept, and their display name is a copy of it until they change it.', field: 'legalName')]
#[Describes('The person\'s own email address. An adult is invited by it, and needs it. A child may be added without one; given, it becomes the address they sign in with, and the link to set up their sign-in is sent to it. The caller\'s own address, and the payer\'s, are refused. The answer is the same whether or not the address is on file.', field: 'email')]
#[Describes('The age group the person is added in, named by the age it starts at, one of the age bands as set (ageBands). A band that ends by 18 adds a child, who is on the plan at once; any other invites an adult. It is never the person\'s age, which comes from a date of birth alone.', field: 'ageBand')]
#[Example(['legalName' => 'Example Person', 'email' => 'person@example.org', 'ageBand' => 18])]
final class AddMembershipPersonRequest extends ApiRequest
{
    use PersonFields;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'legalName' => $this->nameRules('required'),
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:254'],
            'ageBand' => ['required', 'integer', 'min:0', 'max:150'],
        ];
    }

    /**
     * What was given.
     */
    public function ask(): PlanPersonAsk
    {
        $email = $this->validated('email');

        return new PlanPersonAsk(trim((string) $this->validated('legalName')), is_string($email) ? trim($email) : null, (int) $this->validated('ageBand'));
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
