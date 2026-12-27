<?php

declare(strict_types=1);

namespace App\Http\Requests\Clients;

use App\Http\Requests\ApiRequest;
use App\Models\SignIn\Client;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\SignIn\RedirectUri;

/**
 * The input of changing a client (API-14): a new name, new return addresses, or both,
 * each address one {@see RedirectUri} allows.
 */
#[Example(['name' => 'Member app', 'redirectUris' => ['https://app.example.org/signedIn']])]
#[MinimumFields(1)]
#[Describes('What the client is called.', field: 'name')]
#[Describes('The exact addresses the sign-in pages may send a person back to, sent whole.', field: 'redirectUris')]
final class ChangeClientRequest extends ApiRequest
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
            'name' => ['sometimes', 'string', 'min:1', 'max:100'],
            'redirectUris' => ['sometimes', 'list', 'min:1', 'max:'.Client::MOST_REDIRECT_URIS],
            'redirectUris.*' => ['string', 'url', 'max:2000', new RedirectUri],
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
    public function redirectUris(): ?array
    {
        $given = $this->validated('redirectUris');

        return is_array($given) ? array_values(array_map(static fn (mixed $address): string => is_string($address) ? $address : '', $given)) : null;
    }
}
