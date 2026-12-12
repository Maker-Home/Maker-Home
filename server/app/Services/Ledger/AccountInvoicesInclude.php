<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Billing\AccountInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Ledger\LedgerInvoice;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Ledger\InvoiceFilter;
use App\Support\Refusal;

/**
 * A payer's invoices as an include of the read of their account (docs/design.md API-25, R577, PAY-5, PAY-32):
 * the first page of the list of the invoices they pay, the newest first, at the list's own default size, which
 * listPersonInvoices goes on from. Both build their page here, so a page and its cursor are the same wherever
 * they are read. A caller given the account is shown the payer's money, which the list asks besides.
 */
final readonly class AccountInvoicesInclude implements RecordInclude
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     */
    public function __construct(
        private LedgerReader $reader,
    ) {}

    /**
     * One page of the payer's invoices, each with what it comes to now.
     *
     * @param  Person  $payer  The payer.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<LedgerInvoice>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $payer, PageRequest $page): Page|Refusal
    {
        $found = $this->reader->invoices(new InvoiceFilter(payer: $payer), $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems(array_values(array_map(LedgerInvoice::of(...), $this->reader->views($found->items))));
    }

    /**
     * Its name: invoices.
     */
    #[\Override]
    public function name(): AccountInclude
    {
        return AccountInclude::Invoices;
    }

    /**
     * The list's own permission, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView];
    }

    /**
     * It asks no reauthentication, as the list asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * None of its own: the read of the account already asks the payer's money, the class its list names.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * Fourteen: the page, and what each invoice comes to now and each fact its rows name, read once for the whole
     * page. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 14;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listPersonInvoices';
    }

    /**
     * Fifty, the list's own default page.
     */
    #[\Override]
    public function size(): int
    {
        return PageRequest::DEFAULT_LIMIT;
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * The first page of the payer's invoices, with the list's total.
     *
     * @param  object  $record  The payer, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<LedgerInvoice>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The invoices are an include of a payer\'s account.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
