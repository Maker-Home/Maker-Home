<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\PersonList;
use App\ApiClient\PersonSort;
use App\ApiClient\Refusal;
use App\ApiClient\SavedMethodFilter;
use App\ApiClient\Standing;
use App\Http\Controllers\Admin\Events\CourseChoices;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListOrder;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;
use App\Support\Admin\MembershipWords;

/**
 * The list of people as it declares itself (docs/design.md ADM-1, listPeople, readPersonNeighbors): the
 * search by name or email; the standing, the plan, whether suspended and whether the person can sign in,
 * shown from the start; their saved payment method, Registered for course, Completed course, Did not
 * complete course and Registered for a coming class, under Add filter; the six orders, by display name, by
 * legal name and by when the record was made, each both ways; and the built-in views. Each filter and
 * order names the permissions the contract says show its field. Each filter on a course stands alone and
 * takes a course of its own, chosen among those the person may list ({@see CourseChoices}): the people
 * registered for one of its classes, or the people who have, or have not, completed it, out of everyone
 * on the list. The members who still need a course are Did not complete course with Standing: Good. The
 * kit has no filter of a course and a yes or no together, so completing is two filters. A coming
 * registration is one for any event. It asks the API for a page of the list, and for a person's neighbors
 * in it, with the query as the list's reader kept it.
 */
final readonly class PeopleList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.people.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listPeople';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a record's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which PeopleAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $standings = [];
        foreach (Standing::cases() as $standing) {
            $standings[$standing->value] = MembershipWords::standing($standing);
        }
        $membership = 'listMemberships';
        $person = 'readPerson';

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            report: ListPeople::REPORT,
            search: ListFilter::text('search', 'Name or email', $person),
            filters: [
                ListFilter::choice('standing', 'Standing', $standings, $membership)->shownFromStart(),
                ListFilter::record('planId', 'Plan', PlanChoices::class, $membership)->shownFromStart(),
                ListFilter::yesOrNo('suspended', 'Suspended', $membership)->shownFromStart(),
                ListFilter::yesOrNo('hasSignIn', 'Can sign in', $person)->shownFromStart(),
                ListFilter::choice('savedMethod', 'Saved payment method', [
                    SavedMethodFilter::None->value => 'None that can be charged',
                    SavedMethodFilter::Chargeable->value => 'Can be charged',
                    SavedMethodFilter::NotOfferedAtCheckout->value => 'At a company not offered at checkout',
                ], 'listPersonPaymentMethods'),
                ListFilter::record('registeredForCourseId', 'Registered for course', CourseChoices::class, $person),
                ListFilter::record('completedCourseId', 'Completed course', CourseChoices::class, 'listCertificationHoldings'),
                ListFilter::record('notCompletedCourseId', 'Did not complete course', CourseChoices::class, 'listCertificationHoldings'),
                ListFilter::yesOrNo('hasComingRegistration', 'Registered for a coming class', 'listPersonEventRegistrations'),
            ],
            orders: [
                new ListOrder(PersonSort::DisplayName->value, 'Display name, A to Z', $person),
                new ListOrder(PersonSort::MinusDisplayName->value, 'Display name, Z to A', $person),
                new ListOrder(PersonSort::LegalName->value, 'Legal name, A to Z', $person),
                new ListOrder(PersonSort::MinusLegalName->value, 'Legal name, Z to A', $person),
                new ListOrder(PersonSort::CreatedAt->value, 'Oldest record first', $person),
                new ListOrder(PersonSort::MinusCreatedAt->value, 'Newest record first', $person),
            ],
            views: [
                new BuiltInView('Good standing', ['standing' => Standing::Good->value]),
                new BuiltInView('In grace', ['standing' => Standing::Grace->value]),
                new BuiltInView('Lapsed', ['standing' => Standing::Lapsed->value]),
                new BuiltInView('Suspended', ['suspended' => 'yes']),
                new BuiltInView('No sign-in', ['hasSignIn' => 'no']),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): PersonList|Refusal
    {
        return $this->api->listPeople(
            search: $query->get('search'),
            standing: Standing::tryFrom($query->get('standing') ?? ''),
            planId: $query->get('planId'),
            suspended: $query->bool('suspended'),
            hasSignIn: $query->bool('hasSignIn'),
            savedMethod: SavedMethodFilter::tryFrom($query->get('savedMethod') ?? ''),
            registeredForCourseId: $query->get('registeredForCourseId'),
            completedCourseId: $query->get('completedCourseId'),
            notCompletedCourseId: $query->get('notCompletedCourseId'),
            hasComingRegistration: $query->bool('hasComingRegistration'),
            sort: PersonSort::tryFrom($query->get(ListDeclaration::SORT) ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }

    /**
     * Ask for a person's neighbors in the list, with the same filters and order, and no page.
     *
     * @param  string  $recordId  The person's id.
     * @param  ListQuery  $query  The list's query.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readPersonNeighbors(
            $recordId,
            search: $query->get('search'),
            standing: Standing::tryFrom($query->get('standing') ?? ''),
            planId: $query->get('planId'),
            suspended: $query->bool('suspended'),
            hasSignIn: $query->bool('hasSignIn'),
            savedMethod: SavedMethodFilter::tryFrom($query->get('savedMethod') ?? ''),
            registeredForCourseId: $query->get('registeredForCourseId'),
            completedCourseId: $query->get('completedCourseId'),
            notCompletedCourseId: $query->get('notCompletedCourseId'),
            hasComingRegistration: $query->bool('hasComingRegistration'),
            sort: PersonSort::tryFrom($query->get(ListDeclaration::SORT) ?? ''),
        );
    }
}
