<?php

declare(strict_types=1);

namespace App\Http\Requests\Refunds;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of an order's place in the list of orders to give money back (ADM-1, PAY-10,
 * PAY-16): the list's own filters, each optional, and no page.
 */
#[Describes('Only orders that stand in one of these states now, by their values with a comma between, as `awaitingConfirmation,lapsed`. Left out for every state.', field: 'state')]
#[Describes('Only refunds stuck at their payment company, sent or pending past the setting\'s age since they were first sent, with `true`; only those not stuck with `false`. Left out for both.', field: 'stuck')]
#[Describes('Only the orders to give back of this payment, by its id. An id that names no payment lists none.', field: 'paymentId')]
#[Filter('state')]
#[Filter('stuck')]
#[Filter('paymentId')]
final class ReadRefundOrderNeighborsRequest extends ApiRequest
{
    use RefundOrderListFields;

    /**
     * The list's filters.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
