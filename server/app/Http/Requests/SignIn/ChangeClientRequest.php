<?php

declare(strict_types=1);

namespace App\Http\Requests\SignIn;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\MinimumFields;

/**
 * The input of changing a client (docs/design.md API-14): a new name, new return addresses, or both.
 */
#[MinimumFields(1)]
final class ChangeClientRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', 'max:100'],
            'returnAddresses' => ['sometimes', 'list', 'min:1', 'max:20'],
            'returnAddresses.*' => ['string', 'url', 'max:2000'],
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
