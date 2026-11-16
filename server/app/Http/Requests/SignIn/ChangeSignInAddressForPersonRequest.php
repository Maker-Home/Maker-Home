<?php

declare(strict_types=1);

namespace App\Http\Requests\SignIn;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of changing another person's sign-in address (docs/design.md MEM-21, D119): the new address,
 * and the type of photo ID the admin checked against the person in front of them. Without the type of
 * ID seen the change is refused.
 */
#[Describes('The new sign-in address. Nothing changes until it is confirmed from that address.', field: 'newAddress')]
#[Describes('The type of photo ID the admin checked against the person in front of them (D119).', field: 'idTypeSeen')]
#[Example(['newAddress' => 'person@example.org', 'idTypeSeen' => 'Government photo ID'])]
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
            'idTypeSeen' => ['required', 'string', 'min:1', 'max:100'],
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
     * The type of photo ID seen.
     */
    public function idTypeSeen(): string
    {
        return (string) $this->validated('idTypeSeen');
    }
}
