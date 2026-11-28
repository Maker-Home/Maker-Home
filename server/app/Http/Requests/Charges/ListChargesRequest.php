<?php

declare(strict_types=1);

namespace App\Http\Requests\Charges;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the charges (docs/design.md PAY-16): only charges that stand in some states, only
 * those stuck or only those not, each if wanted, as {@see ChargeListFields}
 * reads them, and the page.
 */
#[Describes('Only charges that stand in one of these states now, by their values with a comma between, as `sending,pending`. Left out for every state.', field: 'state')]
#[Describes('Only charges stuck at their payment company, sent or pending past the setting\'s age since they were first sent, with `true`; only those not stuck with `false`. Left out for both.', field: 'stuck')]
#[Filter('state')]
#[Filter('stuck')]
final class ListChargesRequest extends ApiRequest
{
    use ChargeListFields;
    use PagedRequest;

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
