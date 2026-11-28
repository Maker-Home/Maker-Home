<?php

declare(strict_types=1);

namespace App\Http\Requests\Payments;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a payment's place in the list of payments (docs/design.md ADM-1, PAY-5): the list's own
 * filter, optional, as {@see PaymentListFields} reads it for the list, and no page.
 */
#[Describes('Only payments this person made.', field: 'personId')]
#[Filter('personId', reads: 'payer')]
final class ReadPaymentNeighborsRequest extends ApiRequest
{
    use PaymentListFields;

    /**
     * The list's filter.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
