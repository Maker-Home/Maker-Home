<?php

declare(strict_types=1);

namespace App\Http\Requests\Payments;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing payments (docs/design.md ADM-1, PAY-5): the payer, optional, as {@see PaymentListFields}
 * reads it, and the page.
 */
#[Describes('Only payments this person made.', field: 'personId')]
#[Filter('personId', reads: 'payer')]
final class ListPaymentsRequest extends ApiRequest
{
    use PagedRequest;
    use PaymentListFields;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->listRules(), ...$this->pageRules()];
    }
}
