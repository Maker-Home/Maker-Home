<?php

declare(strict_types=1);

namespace App\Http\Requests\PaymentReports;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a dispute's place in the list of disputes (docs/design.md ADM-1, PAY-11): the list's own
 * filter, optional, as {@see DisputeListFields} reads it for the list, and no page.
 */
#[Describes('Whether to list only the disputes opened and not decided. Left out, every dispute is listed.', field: 'open')]
#[Filter('open', reads: 'state')]
final class ReadDisputeNeighborsRequest extends ApiRequest
{
    use DisputeListFields;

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
