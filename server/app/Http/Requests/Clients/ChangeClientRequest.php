<?php

declare(strict_types=1);

namespace App\Http\Requests\Clients;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\MinimumFields;
use App\Support\SignIn\ReturnAddress;

/**
 * The input of changing a client (docs/design.md API-14): a new name, new return addresses, or both,
 * each address one {@see ReturnAddress} allows (R62).
 */
#[MinimumFields(1)]
final class ChangeClientRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string|ReturnAddress>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', 'max:100'],
            'returnAddresses' => ['sometimes', 'list', 'min:1', 'max:20'],
            'returnAddresses.*' => ['string', 'url', 'max:2000', new ReturnAddress],
        ];
    }

    /**
     * The new name; null when it is left as it is.
     */
    public function name(): ?string
    {
        $name = $this->validated('name');

        return is_string($name) ? $name : null;
    }

    /**
     * The new addresses; null when they are left as they are.
     *
     * @return ?list<string>
     */
    public function returnAddresses(): ?array
    {
        $given = $this->validated('returnAddresses');

        return is_array($given) ? array_values(array_map(static fn (mixed $address): string => is_string($address) ? $address : '', $given)) : null;
    }
}
