<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\TeachingOfferList;
use App\ApiClient\TeachingOfferStatus;
use App\Http\Controllers\Admin\Sessions\ProgramChoices;
use App\Http\Controllers\Admin\Sessions\RecentSessionChoices;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The Offers tab of the Demand page as its list declares itself (docs/design.md ADM-1, EVT-18,
 * listTeachingOffers): the program, the class and the status, each shown from the start, and the built-in
 * view Open, which the tab opens. It has no search, no orders, no report and no stepping, since the
 * operation takes none of them. It asks the API for a page of the offers with the query as the list's
 * reader kept it.
 */
final readonly class OffersList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.demand.offers';

    /** The operation that answers the list. */
    public const string OPERATION = 'listTeachingOffers';

    /** The address's field of the class. */
    public const string CLASS_FIELD = 'sessionId';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which DemandAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::record(DemandTabs::PROGRAM, 'Program', ProgramChoices::class)->shownFromStart(),
                ListFilter::record(self::CLASS_FIELD, 'Class', RecentSessionChoices::class)->shownFromStart(),
                ListFilter::choice(DemandTabs::STATUS, 'Status', DemandTabs::statuses(TeachingOfferStatus::cases()))->shownFromStart(),
            ],
            views: [DemandTabs::openView()],
        );
    }

    /**
     * A page of the offers.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): TeachingOfferList|Refusal
    {
        return $this->pool->listTeachingOffers(
            programId: $query->get(DemandTabs::PROGRAM),
            sessionId: $query->get(self::CLASS_FIELD),
            status: TeachingOfferStatus::tryFrom($query->get(DemandTabs::STATUS) ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
