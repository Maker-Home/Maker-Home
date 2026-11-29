<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\LedgerInvoiceList;
use App\ApiClient\LedgerInvoiceState;
use App\ApiClient\LedgerInvoiceType;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;
use App\Support\Admin\MoneyWords;

/**
 * The list of invoices as it declares itself (docs/design.md ADM-1, PAY-5, listInvoices,
 * readInvoiceNeighbors): where an invoice stands, its type, whether it is overdue and the days it was
 * created in, shown from the start; and the payer, which a person's account page sets. It has no search
 * and no orders, since the operation takes neither. Each filter is shown to a person who may call
 * `readAccount`, which asks the permission the contract shows it with. The days are each the moment it begins in the organization's time zone, to the API
 * and to the report `invoiceList`. Its built-in views: Unpaid, Partially paid and Overdue. It asks the API
 * for a page of the list, and for an invoice's neighbors in it, with the query as the list's reader kept it.
 */
final readonly class InvoiceList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.invoices.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listInvoices';

    /** The report of this list, which takes its filters by the same names. */
    public const string REPORT = 'invoiceList';

    /** The address's field of the payer, which a person's account page sets. */
    public const string PAYER = 'personId';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a record's neighbors.
     * @param  OrganizationTime  $time  The organization's time zone, which a day of the filters is in.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
        private OrganizationTime $time,
    ) {}

    /**
     * The list's declaration, which AdminInvoicesServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $states = [];
        foreach (LedgerInvoiceState::cases() as $state) {
            $states[$state->value] = MoneyWords::invoiceState($state);
        }
        $types = [];
        foreach (LedgerInvoiceType::cases() as $type) {
            $types[$type->value] = MoneyWords::invoiceType($type);
        }
        $account = 'readAccount';

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            report: self::REPORT,
            filters: [
                ListFilter::choice('state', 'Status', $states, $account)->shownFromStart(),
                ListFilter::choice('type', 'Type', $types, $account)->shownFromStart(),
                ListFilter::yesOrNo('overdue', 'Overdue', $account)->shownFromStart(),
                ListFilter::days('raisedFrom', 'raisedBefore', 'Created', $account)->asMoments()->withPreset('raisedPreset')->shownFromStart(),
                ListFilter::record(self::PAYER, 'Payer', null, $account)->setElsewhere(),
            ],
            views: [
                new BuiltInView('Unpaid', ['state' => LedgerInvoiceState::Open->value]),
                new BuiltInView('Partially paid', ['state' => LedgerInvoiceState::PartPaid->value]),
                new BuiltInView('Overdue', ['overdue' => 'yes']),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): LedgerInvoiceList|Refusal
    {
        $zone = $this->time->zone();

        return $this->api->listInvoices(
            personId: $query->get(self::PAYER),
            type: LedgerInvoiceType::tryFrom($query->get('type') ?? ''),
            state: LedgerInvoiceState::tryFrom($query->get('state') ?? ''),
            raisedFrom: $query->moment('raisedFrom', $zone),
            raisedBefore: $query->moment('raisedBefore', $zone),
            raisedPreset: $query->preset('raisedPreset')?->value,
            overdue: $query->bool('overdue'),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }

    /**
     * Ask for an invoice's neighbors in the list, with the same filters, and no page.
     *
     * @param  string  $recordId  The invoice's id.
     * @param  ListQuery  $query  The list's query.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        $zone = $this->time->zone();

        return $this->pool->readInvoiceNeighbors(
            $recordId,
            personId: $query->get(self::PAYER),
            type: LedgerInvoiceType::tryFrom($query->get('type') ?? ''),
            state: LedgerInvoiceState::tryFrom($query->get('state') ?? ''),
            raisedFrom: $query->moment('raisedFrom', $zone),
            raisedBefore: $query->moment('raisedBefore', $zone),
            raisedPreset: $query->preset('raisedPreset')?->value,
            overdue: $query->bool('overdue'),
        );
    }
}
