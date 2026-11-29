<?php

declare(strict_types=1);

namespace App\Http\Requests\RecurringItems;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a holding's place in the list of holdings (docs/design.md ADM-1, SVC-7): the list's own
 * filters, each optional, as {@see RecurringItemListFields} reads them for the list, and no page.
 */
#[Describes('Words each found in the holder\'s display name, and in their legal name or email address for a caller who sees those of everyone.', field: 'search')]
#[Filter('search', reads: 'holder')]
#[Describes('Only holdings of this service.', field: 'itemId')]
#[Describes('Only holdings that stand so today.', field: 'state')]
#[Describes('Only holdings active or in grace today whose last paid day is before this day, in the organization\'s days.', field: 'expiringBefore')]
#[Filter('itemId', reads: 'item')]
#[Filter('state')]
#[Describes('`true` for only the holdings whose latest term was given under an item\'s included units, `false` for only those whose latest term was not. Left out for both.', field: 'included')]
#[Filter('expiringBefore', reads: 'paidThrough')]
#[Filter('included', reads: 'includedWith')]
#[Describes('Only holdings this system bills (`here`), or only those the store they came from still bills (`importSource`).', field: 'billedBy')]
#[Filter('billedBy')]
final class ReadRecurringItemNeighborsRequest extends ApiRequest
{
    use RecurringItemListFields;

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
