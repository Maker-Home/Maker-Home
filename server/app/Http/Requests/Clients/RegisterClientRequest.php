<?php

declare(strict_types=1);

namespace App\Http\Requests\Clients;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Example;
use App\Support\SignIn\ReturnAddress;

/**
 * The input of registering a client (docs/design.md API-14): its name and the exact addresses it may
 * send people back to, each one {@see ReturnAddress} allows (R62).
 */
#[Example(['name' => 'Reference frontend', 'returnAddresses' => ['https://frontend.example.org/signedIn']])]
final class RegisterClientRequest extends ApiRequest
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
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'returnAddresses' => ['required', 'list', 'min:1', 'max:20'],
            'returnAddresses.*' => ['string', 'url', 'max:2000', new ReturnAddress],
        ];
    }

    /**
     * The name.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * The addresses, as sent.
     *
     * @return list<string>
     */
    public function returnAddresses(): array
    {
        $given = $this->validated('returnAddresses');

        return array_values(array_map(static fn (mixed $address): string => is_string($address) ? $address : '', is_array($given) ? $given : []));
    }
}
