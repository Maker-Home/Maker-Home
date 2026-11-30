<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of replacing an integration key (docs/design.md API-22, HW-4): nothing, or, for a key tied to a
 * piece whose type says its key is sent, the address to send the new key to.
 */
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
     * The address to send the new key to, an IPv4 address; null where none was sent.
     */
    public function sendTo(): ?string
    {
        return SendToField::of($this);
    }
}
