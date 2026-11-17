<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of keeping a discount code with a purchase (docs/design.md PAY-17, R622): the purchase's secret
 * and the code as the buyer typed it.
 */
#[Describes('The secret the purchase was made with, which is its credential: its id alone is none.', field: 'secret')]
#[Describes('The discount code the buyer typed, in any case. A code that cannot be used is refused, whatever the reason, and counted as a wrong guess against the caller\'s address.', field: 'code')]
final class SetPurchaseDiscountCodeRequest extends ApiRequest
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
            'secret' => ['required', 'string', 'max:'.PurchaseSecretRequest::SECRET_MAX_LENGTH],
            'code' => ['required', 'string', 'min:1', 'max:40'],
        ];
    }

    /**
     * The purchase's secret.
     */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }

    /**
     * The code as typed.
     */
    public function code(): string
    {
        return (string) $this->validated('code');
    }
}
