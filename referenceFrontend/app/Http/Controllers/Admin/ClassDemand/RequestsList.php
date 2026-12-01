<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiPool;
use App\ApiClient\ClassRequestList;
use App\ApiClient\ClassRequestStatus;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The people interested in one course, and the Suggestions tab of Class demand, as each list declares
 * itself (docs/design.md ADM-1, EVT-17, EVT-20, listClassRequests): the status, shown from the start, and
 * the built-in view Open, which the ways in open. The people interested are kept to the course a course's
 * row or page sets, which has no pill; the suggestions are the requests with no course. Neither has a
 * search, orders, a report or stepping, since the operation takes none of them. Each asks the API for a
 * page of its requests with the query as the list's reader kept it.
 */
final readonly class RequestsList
{
    /** The named route of the people interested in one course. */
    public const string ROUTE = 'admin.classDemand.requests';

    /** The operation that answers the list. */
    public const string OPERATION = 'listClassRequests';

    /** The named route of the Suggestions tab. */
    public const string SUGGESTIONS = 'admin.classDemand.suggestions';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The declaration of the people interested in one course, which ClassDemandAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice(ClassDemandTabs::STATUS, 'Status', ClassDemandTabs::statuses(ClassRequestStatus::cases()))->shownFromStart(),
                ListFilter::record(ClassDemandTabs::COURSE, 'Course', null)->setElsewhere(),
            ],
            views: [ClassDemandTabs::openView()],
        );
    }

    /**
     * The declaration of the Suggestions tab, which ClassDemandAdminServiceProvider registers.
     */
    public static function suggestions(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::SUGGESTIONS,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice(ClassDemandTabs::STATUS, 'Status', ClassDemandTabs::statuses(ClassRequestStatus::cases()))->shownFromStart(),
            ],
            views: [ClassDemandTabs::openView()],
        );
    }

    /**
     * A page of the requests: the suggestions, or those for the course the query keeps.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     * @param  bool  $suggestions  Whether the list is the suggestions.
     */
    public function page(ListQuery $query, bool $suggestions): ClassRequestList|Refusal
    {
        return $this->pool->listClassRequests(
            courseId: $suggestions ? null : $query->get(ClassDemandTabs::COURSE),
            status: ClassRequestStatus::tryFrom($query->get(ClassDemandTabs::STATUS) ?? ''),
            suggestion: $suggestions,
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
