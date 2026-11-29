<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\LedgerPaymentList;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of payments as it declares itself (docs/design.md ADM-1, PAY-5, listPayments,
 * readPaymentNeighbors): its one filter, the payer, which a person's account page sets, shown to a person
 * who may call `readAccount`, which asks the permission the contract shows it with. It has no search, no
 * orders and no built-in views, since the operation takes no more. Its report is `paymentList`, which takes
 * the payer by the same name. It asks the API for a page of the list with the query as the list's reader
 * kept it. A payment's page opened from it steps through it, its neighbors read from the server with the
 * same payer.
 */
final readonly class PaymentList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.payments.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listPayments';

    /** The report of this list, which takes its filter by the same name. */
    public const string REPORT = 'paymentList';

    /** The address's field of the payer, which a person's account page sets. */
    public const string PAYER = 'personId';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a payment's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminPaymentsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            report: self::REPORT,
            filters: [
                ListFilter::record(self::PAYER, 'Payer', null, 'readAccount')->setElsewhere(),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): LedgerPaymentList|Refusal
    {
        return $this->api->listPayments(
            personId: $query->get(self::PAYER),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }

    /**
     * Ask for a payment's neighbors in the list, with the payer the list's address holds.
     *
     * @param  string  $recordId  The payment's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readPaymentNeighbors($recordId, $query->get(self::PAYER));
    }
}
