<?php

declare(strict_types=1);

namespace App\Http\Requests\Clients;

use App\Http\Requests\ApiRequest;
use App\Models\SignIn\Client;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\SignIn\RedirectUri;

/**
 * The input of registering a client (API-14): its name and the exact addresses it may
 * send people back to, each one {@see RedirectUri} allows.
 */
#[Example(['name' => 'Reference frontend', 'redirectUris' => ['https://frontend.example.org/signedIn']])]
#[Describes('What the client is called.', field: 'name')]
#[Describes('The exact addresses the sign-in pages may send a person back to.', field: 'redirectUris')]
final class RegisterClientRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string|RedirectUri>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'redirectUris' => ['required', 'list', 'min:1', 'max:'.Client::MOST_REDIRECT_URIS],
            'redirectUris.*' => ['string', 'url', 'max:2000', new RedirectUri],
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
    public function redirectUris(): array
    {
        $given = $this->validated('redirectUris');

        return array_values(array_map(static fn (mixed $address): string => is_string($address) ? $address : '', is_array($given) ? $given : []));
    }
}
