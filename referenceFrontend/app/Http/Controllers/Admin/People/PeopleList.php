<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PermissionKey;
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
 * shown from the start; whether they have a chat account, their saved payment method, whether they
 * hold what entering requires, the course, whether it was completed and whether they are registered for a
 * coming class, under Add filter; the six orders, by display name, by legal name and by when the record was made, each both ways; and the built-in views. Each filter and order names the permissions the
 * contract says show its field. The course gives the people of it as the API gives them: everyone
 * registered for one of its classes and, for a course whose roster is everyone who has not completed it,
 * the members in good standing who have not; the API refuses that second scope to a person who may not see
 * standing, and the refusal is drawn above the list. The course is chosen among those the person may list
 * ({@see CourseChoices}). Whether it was completed is offered only beside a course. A coming registration is
 * one for any event, not only that course's. It asks the API for a page of the list, and for a person's
 * neighbors in it, with the query as the list's reader kept it.
 */
final readonly class PeopleList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.people.index';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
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
        $membership = PermissionKey::MembersMembershipView;
        $person = PermissionKey::MembersPersonView;

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: 'listPeople',
            neighbors: self::class,
            report: ListPeople::REPORT,
            search: ListFilter::text('search', 'Name or email', $person),
            filters: [
                ListFilter::choice('standing', 'Standing', $standings, $membership)->shownFromStart(),
                ListFilter::record('planId', 'Plan', PlanChoices::class, $membership)->shownFromStart(),
                ListFilter::yesOrNo('suspended', 'Suspended', $membership)->shownFromStart(),
                ListFilter::yesOrNo('hasSignIn', 'Can sign in', $person)->shownFromStart(),
                ListFilter::yesOrNo('hasChatAccount', 'Has a chat account', $person),
                ListFilter::choice('savedMethod', 'Saved payment method', [
                    SavedMethodFilter::None->value => 'None that can be charged',
                    SavedMethodFilter::Chargeable->value => 'Can be charged',
                    SavedMethodFilter::NotOfferedAtCheckout->value => 'At a company not offered at checkout',
                ], PermissionKey::MoneyPaymentMethodView),
                ListFilter::yesOrNo('holdsCertificationsToEnter', 'Holds what entering requires', PermissionKey::CertificationsHoldingView),
                ListFilter::record('course', 'People of a course', CourseChoices::class, $person),
                ListFilter::yesOrNo('courseCompleted', 'Completed it', PermissionKey::CertificationsHoldingView)->onlyWith('course', 'Choose a course first.'),
                ListFilter::yesOrNo('hasComingRegistration', 'Registered for a coming class', PermissionKey::EventsRegistrationViewAll),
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
            hasChatAccount: $query->bool('hasChatAccount'),
            savedMethod: SavedMethodFilter::tryFrom($query->get('savedMethod') ?? ''),
            holdsCertificationsToEnter: $query->bool('holdsCertificationsToEnter'),
            course: $query->get('course'),
            courseCompleted: $query->bool('courseCompleted'),
            hasComingRegistration: $query->bool('hasComingRegistration'),
            sort: PersonSort::tryFrom($query->get(ListDeclaration::SORT) ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
        );
    }

    /**
     * A person's neighbors in the list, with the same filters and order, and no page.
     *
     * @param  string  $recordId  The person's id.
     * @param  ListQuery  $query  The list's query.
     */
    #[\Override]
    public function neighbors(string $recordId, ListQuery $query): ListNeighbors|Refusal
    {
        return $this->api->readPersonNeighbors(
            $recordId,
            search: $query->get('search'),
            standing: Standing::tryFrom($query->get('standing') ?? ''),
            planId: $query->get('planId'),
            suspended: $query->bool('suspended'),
            hasSignIn: $query->bool('hasSignIn'),
            hasChatAccount: $query->bool('hasChatAccount'),
            savedMethod: SavedMethodFilter::tryFrom($query->get('savedMethod') ?? ''),
            holdsCertificationsToEnter: $query->bool('holdsCertificationsToEnter'),
            course: $query->get('course'),
            courseCompleted: $query->bool('courseCompleted'),
            hasComingRegistration: $query->bool('hasComingRegistration'),
            sort: PersonSort::tryFrom($query->get(ListDeclaration::SORT) ?? ''),
        );
    }
}
