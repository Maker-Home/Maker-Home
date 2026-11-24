<?php

declare(strict_types=1);

namespace App\Http\Requests\Invoices;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\InvoiceListFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing invoices (docs/design.md ADM-1, PAY-5): the filters, each optional, and the page, as
 * {@see InvoiceListFields} reads them.
 */
#[Describes('Only invoices this person pays.', field: 'personId')]
#[Describes('Only invoices of this type.', field: 'type')]
#[Describes('Only invoices that stand so now.', field: 'state')]
#[Describes('Only invoices raised at or after this time.', field: 'raisedFrom')]
#[Describes('Only invoices raised before this time.', field: 'raisedBefore')]
#[Describes(DayRange::DESCRIPTION, field: 'raisedPreset', checkedBeyondRules: true)]
#[Describes('True for only invoices with something owed past their due day; false for only those without.', field: 'overdue')]
#[Filter('personId', reads: 'payer')]
#[Filter('type')]
#[Filter('state')]
#[Filter('raisedFrom', reads: 'raisedAt')]
#[Filter('raisedBefore', reads: 'raisedAt')]
#[Filter('raisedPreset', reads: 'raisedAt')]
#[Filter('overdue')]
#[DayRange(from: 'raisedFrom', to: 'raisedBefore', preset: 'raisedPreset', moments: true)]
final class ListInvoicesRequest extends ApiRequest
{
    use InvoiceListFields;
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
