<?php

declare(strict_types=1);

namespace App\Http\Requests\Ledger;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of an invoice's place in a list of invoices (docs/design.md ADM-1, R526): the list's own
 * filters, each optional, as {@see InvoiceListFields} reads them, and no page.
 */
#[Describes('Only invoices this person pays.', field: 'personId')]
#[Describes('Only invoices of this kind.', field: 'kind')]
#[Describes('Only invoices that stand so now.', field: 'state')]
#[Describes('Only invoices raised at or after this time.', field: 'raisedFrom')]
#[Describes('Only invoices raised before this time.', field: 'raisedBefore')]
#[Describes('True for only invoices with something owed past their due day; false for only those without.', field: 'overdue')]
final class ReadInvoiceNeighborsRequest extends ApiRequest
{
    use InvoiceListFields;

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
