<?php

declare(strict_types=1);

namespace App\Http\Requests\RecurringItems;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing holdings of extra items (docs/design.md SVC-7, SVC-11, API-5, ADM-1): words to find
 * in the holder's name, the item, the state today, a last paid day, whether it is included and who bills it
 * to keep to, each optional, as {@see RecurringItemListFields} reads them, and the page.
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
final class ListRecurringItemsRequest extends ApiRequest
{
    use PagedRequest;
    use RecurringItemListFields;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->listRules(),
            ...$this->pageRules(),
        ];
    }
}
