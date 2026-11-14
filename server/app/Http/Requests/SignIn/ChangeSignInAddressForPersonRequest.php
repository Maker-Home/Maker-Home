<?php

declare(strict_types=1);

namespace App\Http\Requests\SignIn;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of changing another person's sign-in address (docs/design.md MEM-21, D119): the new address,
 * and the kind of photo ID the volunteer checked against the person in front of them. Without the kind of
 * ID seen the change is refused.
 */
#[Describes('The new sign-in address. Nothing changes until it is confirmed from that address.', field: 'newAddress')]
#[Describes('The kind of photo ID the volunteer checked against the person in front of them (D119).', field: 'idKindSeen')]
#[Example(['newAddress' => 'person@example.org', 'idKindSeen' => 'Government photo ID'])]
final class ChangeSignInAddressForPersonRequest extends ApiRequest
{
    /**
     * The new address and the ID seen.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'newAddress' => ['required', 'string', 'email', 'max:254'],
            'idKindSeen' => ['required', 'string', 'min:1', 'max:100'],
        ];
    }

    /**
     * The new sign-in address.
     */
    public function newAddress(): string
    {
        return (string) $this->validated('newAddress');
    }

    /**
     * The kind of photo ID seen.
     */
    public function idKindSeen(): string
    {
        return (string) $this->validated('idKindSeen');
    }
}
