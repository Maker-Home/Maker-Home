<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\ApiPool;
use App\ApiClient\BillerSwitchList as BillerSwitches;
use App\ApiClient\BillerSwitchSort;
use App\ApiClient\MembershipBiller;
use App\ApiClient\Refusal;
use App\ApiClient\SourceRenewal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListOrder;
use App\Support\Admin\Lists\ListQuery;

/**
 * The Billing switch list as it declares itself (docs/design.md ADM-1, MIG-16, MIG-17,
 * listBillerSwitches): Biller, Ready and Renews at the source, each shown from the start, and the order
 * Paid through. It has no search, no built-in views, no report and no stepping. The contract names no
 * permission on any filter. It asks the API for a page of the list with the query as the list's reader
 * kept it, fifty memberships a page.
 */
final readonly class BillerSwitchList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.billingSwitch.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listBillerSwitches';

    /** The values of the Ready filter, as the address holds them, and what each says. */
    public const array READY = ['yes' => 'Ready', 'no' => 'Not ready'];

    /** How many memberships a page of the list shows. */
    public const int PAGE_SIZE = 50;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminBillingSwitchServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $billers = [];
        foreach ([MembershipBiller::ImportSource, MembershipBiller::Here] as $biller) {
            $billers[$biller->value] = BillerSwitchWords::biller($biller);
        }
        $renewals = [];
        foreach (SourceRenewal::cases() as $renewal) {
            $renewals[$renewal->value] = BillerSwitchWords::renewal($renewal);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice('billedBy', 'Biller', $billers)->shownFromStart(),
                ListFilter::choice('ready', 'Ready', self::READY)->shownFromStart(),
                ListFilter::choice('sourceRenewal', 'Renews at the source', $renewals)->shownFromStart(),
            ],
            orders: [new ListOrder(BillerSwitchSort::PaidThrough->value, 'Paid through')],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): BillerSwitches|Refusal
    {
        return $this->pool->listBillerSwitches(
            billedBy: MembershipBiller::tryFrom($query->get('billedBy') ?? ''),
            ready: $query->bool('ready'),
            sourceRenewal: SourceRenewal::tryFrom($query->get('sourceRenewal') ?? ''),
            sort: BillerSwitchSort::tryFrom($query->get(ListDeclaration::SORT) ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            limit: self::PAGE_SIZE,
            returnTotalSize: true,
        )->answer();
    }
}
