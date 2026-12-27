<?php

declare(strict_types=1);

namespace App\Http\Requests\Refunds;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the orders to give money back (PAY-10, PAY-16): only orders that
 * stand in some states, only those stuck or only those not, each if wanted, and the page.
 */
#[Describes('Only orders that stand in one of these states now, by their values with a comma between, as `awaitingConfirmation,lapsed`. Left out for every state.', field: 'state')]
#[Describes('Only refunds stuck at their payment company, sent or pending past the setting\'s age since they were first sent, with `true`; only those not stuck with `false`. Left out for both.', field: 'stuck')]
#[Describes('Only the orders to give back of this payment, by its id. An id that names no payment lists none.', field: 'paymentId')]
#[Filter('state')]
#[Filter('stuck')]
#[Filter('paymentId')]
final class ListRefundOrdersRequest extends ApiRequest
{
    use PagedRequest;
    use RefundOrderListFields;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->listRules(), ...$this->pageRules()];
    }
}
