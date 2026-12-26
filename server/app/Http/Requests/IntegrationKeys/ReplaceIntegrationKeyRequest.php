<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of replacing an integration key (API-22, HW-4): nothing, or, for a key tied to a
 * piece whose type says its key is sent, the address to send the new key to.
 */
#[Example(['sendTo' => '192.0.2.31'])]
#[Describes(SendToField::WORDS, field: SendToField::FIELD)]
final class ReplaceIntegrationKeyRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [SendToField::FIELD => SendToField::rules()];
    }

    /**
     * What a person is told for an address that is not one.
     *
     * @return array<string, string>
     */
    #[\Override]
    public function messages(): array
    {
        return [...parent::messages(), ...SendToField::messages()];
    }

    /**
     * The address to send the new key to, an IPv4 address; null where none was sent.
     */
    public function sendTo(): ?string
    {
        return SendToField::of($this);
    }
}
