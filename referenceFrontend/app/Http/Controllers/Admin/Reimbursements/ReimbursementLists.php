<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reimbursements;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\ReimbursementMethod;
use App\ApiClient\ReimbursementRequestList;
use App\ApiClient\ReimbursementRequestState;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The lists of the Waiting and All tabs of the page Reimbursements as they declare themselves (docs/design.md
 * ADM-1, PAY-78, listReimbursementRequests): Waiting by person and by way, All by person, by where it stands and
 * by way, each filter shown from the start. Neither has a search, orders, built-in views, a report or stepping,
 * since the operation takes none of them. Each asks the API for a page of the requests with the query as the
 * list's reader kept it, the oldest first.
 */
final readonly class ReimbursementLists
{
    /** The named route of the Waiting tab's list. */
    public const string WAITING = 'admin.reimbursements.index';

    /** The named route of the All tab's list. */
    public const string ALL = 'admin.reimbursements.all';

    /** The operation that answers both. */
    public const string OPERATION = 'listReimbursementRequests';

    /** The address's field of the person. */
    public const string PERSON = 'personId';

    /** The address's field of the way. */
    public const string METHOD = 'method';

    /** The address's field of where a request stands. */
    public const string STATE = 'state';

    /** The ways, as a filter offers them. */
    private const array METHODS = ['paidOut' => 'Paid out', 'credit' => 'Credit'];

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * The Waiting tab's list's declaration, which AdminReimbursementsServiceProvider registers.
     */
    public static function waiting(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::WAITING,
            operation: self::OPERATION,
            filters: [
                ListFilter::person(self::PERSON, 'Person')->shownFromStart(),
                ListFilter::choice(self::METHOD, 'Way', self::METHODS)->shownFromStart(),
            ],
        );
    }

    /**
     * The All tab's list's declaration, which AdminReimbursementsServiceProvider registers.
     */
    public static function all(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ALL,
            operation: self::OPERATION,
            filters: [
                ListFilter::person(self::PERSON, 'Person')->shownFromStart(),
                ListFilter::choice(self::STATE, 'Stands', [
                    ReimbursementRequestState::Waiting->value => 'Waiting',
                    ReimbursementRequestState::Approved->value => 'Approved',
                    ReimbursementRequestState::Declined->value => 'Declined',
                    ReimbursementRequestState::Withdrawn->value => 'Withdrawn',
                    ReimbursementRequestState::Voided->value => 'Voided',
                ])->shownFromStart(),
                ListFilter::choice(self::METHOD, 'Way', self::METHODS)->shownFromStart(),
            ],
        );
    }

    /**
     * A page of the requests that wait.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function waitingPage(ListQuery $query): ReimbursementRequestList|Refusal
    {
        return $this->pool->listReimbursementRequests(
            personId: $query->get(self::PERSON),
            method: self::method($query),
            state: ReimbursementRequestState::Waiting->value,
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }

    /**
     * A page of every request, as the filters narrow it.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function allPage(ListQuery $query): ReimbursementRequestList|Refusal
    {
        return $this->pool->listReimbursementRequests(
            personId: $query->get(self::PERSON),
            method: self::method($query),
            state: $query->get(self::STATE),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }

    /**
     * The way the query asks for; null for both.
     *
     * @param  ListQuery  $query  The list's query.
     */
    private static function method(ListQuery $query): ?ReimbursementMethod
    {
        $asked = $query->get(self::METHOD);

        return $asked === null ? null : ReimbursementMethod::tryFrom($asked);
    }
}
