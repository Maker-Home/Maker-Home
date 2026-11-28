<?php

declare(strict_types=1);

namespace App\Http\Requests\Charges;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a charge's place in the list of charges (docs/design.md ADM-1, PAY-16): the list's own
 * filters, each optional, as {@see ChargeListFields} reads them for the list, and no page.
 */
#[Describes('Only charges that stand in one of these states now, by their values with a comma between, as `sending,pending`. Left out for every state.', field: 'state')]
#[Describes('Only charges stuck at their payment company, sent or pending past the setting\'s age since they were first sent, with `true`; only those not stuck with `false`. Left out for both.', field: 'stuck')]
#[Filter('state')]
#[Filter('stuck')]
final class ReadChargeNeighborsRequest extends ApiRequest
{
    use ChargeListFields;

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
