<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\LedgerPaymentList;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of payments as it declares itself (docs/design.md ADM-1, PAY-5, listPayments): its one filter,
 * the payer, which a person's account page sets, shown with `money.account.view` as the contract says. It
 * has no search, no orders and no built-in views, since the operation takes no more; and no stepping,
 * since the API has no read of a payment's neighbors. Its report is `paymentList`, which takes the payer
 * by the same name. It asks the API for a page of the list with the query as the list's reader kept it.
 */
final readonly class PaymentList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.payments.index';

    /** The report of this list, which takes its filter by the same name. */
    public const string REPORT = 'paymentList';

    /** The address's field of the payer, which a person's account page sets. */
    public const string PAYER = 'personId';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which AdminPaymentsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: 'listPayments',
            report: self::REPORT,
            filters: [
                ListFilter::record(self::PAYER, 'Payer', null, PermissionKey::MoneyAccountView, PermissionKey::MoneyAccountMineView)->setElsewhere(),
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
        );
    }
}
