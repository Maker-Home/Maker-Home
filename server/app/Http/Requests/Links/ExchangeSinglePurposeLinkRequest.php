<?php

declare(strict_types=1);

namespace App\Http\Requests\Links;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;

/**
 * The input of exchanging a single-purpose link (docs/design.md API-19, SEC-32): the secret the link's
 * address carried, which the page that opened it takes out of the address and sends here at once. The
 * secret is a secret input (LOG-3): never logged, kept or repeated back.
 */
#[Describes('The secret from the link\'s address, as it was there. A secret that does not work is refused, whatever the reason, and counted as a wrong guess against the caller\'s address.', field: 'secret')]
#[SecretInput('secret')]
#[Example(['secret' => 'SampleSecretFromTheLinkAddressOnly0123456789'])]
final class ExchangeSinglePurposeLinkRequest extends ApiRequest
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
            'secret' => ['required', 'string', 'min:1', 'max:200'],
        ];
    }

    /**
     * The secret.
     */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }
}
