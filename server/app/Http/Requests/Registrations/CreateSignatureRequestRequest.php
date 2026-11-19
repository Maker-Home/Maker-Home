<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Enums\Registrations\SignatureRequestDelivery;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of making a signature request for a person who waits on the waiver (docs/design.md AGR-6):
 * how it reaches them. A code, shown on the instructor's card, is the one way taken.
 */
#[Describes('How the request reaches the person: `code`, shown on the card for them to scan with their own phone.', field: 'delivery')]
final class CreateSignatureRequestRequest extends ApiRequest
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
            'delivery' => ['required', 'string', 'in:'.SignatureRequestDelivery::Code->value],
        ];
    }

    /**
     * How it reaches the person.
     */
    public function delivery(): SignatureRequestDelivery
    {
        return SignatureRequestDelivery::from((string) $this->validated('delivery'));
    }
}
