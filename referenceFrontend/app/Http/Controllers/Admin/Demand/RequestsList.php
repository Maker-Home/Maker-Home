<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\SessionRequestList;
use App\ApiClient\SessionRequestStatus;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The people interested in one program, and the Suggestions tab of the Demand page, as each list declares
 * itself (docs/design.md ADM-1, EVT-17, EVT-20, listSessionRequests): the status, shown from the start, and
 * the built-in view Open, which the ways in open. The people interested are kept to the program a program's
 * row or page sets, which has no pill; the suggestions are the requests with no program. Neither has a
 * search, orders, a report or stepping, since the operation takes none of them. Each asks the API for a
 * page of its requests with the query as the list's reader kept it.
 */
final readonly class RequestsList
{
    /** The named route of the people interested in one program. */
    public const string ROUTE = 'admin.demand.requests';

    /** The operation that answers the list. */
    public const string OPERATION = 'listSessionRequests';

    /** The named route of the Suggestions tab. */
    public const string SUGGESTIONS = 'admin.demand.suggestions';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The declaration of the people interested in one program, which DemandAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice(DemandTabs::STATUS, 'Status', DemandTabs::statuses(SessionRequestStatus::cases()))->shownFromStart(),
                ListFilter::record(DemandTabs::PROGRAM, 'Program', null)->setElsewhere(),
            ],
            views: [DemandTabs::openView()],
        );
    }

    /**
     * The declaration of the Suggestions tab, which DemandAdminServiceProvider registers.
     */
    public static function suggestions(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::SUGGESTIONS,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice(DemandTabs::STATUS, 'Status', DemandTabs::statuses(SessionRequestStatus::cases()))->shownFromStart(),
            ],
            views: [DemandTabs::openView()],
        );
    }

    /**
     * A page of the requests: the suggestions, or those for the program the query keeps.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     * @param  bool  $suggestions  Whether the list is the suggestions.
     */
    public function page(ListQuery $query, bool $suggestions): SessionRequestList|Refusal
    {
        return $this->pool->listSessionRequests(
            programId: $suggestions ? null : $query->get(DemandTabs::PROGRAM),
            status: SessionRequestStatus::tryFrom($query->get(DemandTabs::STATUS) ?? ''),
            suggestion: $suggestions,
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
