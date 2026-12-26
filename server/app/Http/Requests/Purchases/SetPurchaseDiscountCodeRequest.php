<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of keeping a discount code with a purchase (PAY-17): the purchase's secret
 * and the code as the buyer typed it.
 */
#[Example(['secret' => 'pK7xQ2mW9zR4tB8nD1vC6hJ3sF5gL0yE', 'code' => 'OPENHOUSE'])]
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

    /** The purchase's secret. */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }

    /** The code as typed. */
    public function code(): string
    {
        return (string) $this->validated('code');
    }
}
