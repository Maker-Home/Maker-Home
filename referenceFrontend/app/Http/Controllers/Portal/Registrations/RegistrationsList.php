<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\Attendance;
use App\ApiClient\RegistrationSort;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListOrder;
use App\Support\Admin\Lists\ListQuery;

/**
 * A person's registrations as their list declares itself, on My registrations and on a guardian's page of
 * a child's (docs/design.md ADM-1, POR-8, listPersonEventRegistrations): the attendance, shown from the
 * start, and the orders by when each was made, newest or oldest first. The list is the person's own, or
 * their child's, which the server gives the guardian, so each is shown with the list's own call and asks
 * no permission beyond it. A child's list is kept to the child its path names, which has no pill. Neither
 * has a search, built-in views, a report or stepping.
 */
final readonly class RegistrationsList
{
    /** The named route of My registrations. */
    public const string ROUTE = 'portal.registrations';

    /** The operation that answers the list. */
    public const string OPERATION = 'listPersonEventRegistrations';

    /** The named route of a child's registrations. */
    public const string CHILD = 'portal.profile.child.registrations';

    /** The route's parameter of the child. */
    public const string CHILD_FIELD = 'personId';

    /** The address's field of the attendance. */
    public const string ATTENDANCE = 'attendance';

    /**
     * The declaration of My registrations, which RegistrationsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [self::attendance()],
            orders: self::orders(),
        );
    }

    /**
     * The declaration of a child's registrations, which RegistrationsServiceProvider registers.
     */
    public static function child(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::CHILD,
            operation: self::OPERATION,
            filters: [self::attendance(), ListFilter::record(self::CHILD_FIELD, 'Child', null)->setElsewhere()],
            orders: self::orders(),
            routeParameters: [self::CHILD_FIELD],
        );
    }

    /**
     * The attendance asked by the query; null for every registration.
     *
     * @param  ListQuery  $query  The list's query.
     */
    public static function attendanceOf(ListQuery $query): ?Attendance
    {
        return Attendance::tryFrom($query->get(self::ATTENDANCE) ?? '');
    }

    /**
     * The order asked by the query; null for the list's own.
     *
     * @param  ListQuery  $query  The list's query.
     */
    public static function sortOf(ListQuery $query): ?RegistrationSort
    {
        return RegistrationSort::tryFrom($query->get(ListDeclaration::SORT) ?? '');
    }

    /**
     * The attendance filter.
     */
    private static function attendance(): ListFilter
    {
        return ListFilter::choice(self::ATTENDANCE, 'Attendance', [Attendance::Attended->value => 'Attended', Attendance::NoShow->value => 'No-show'])->shownFromStart();
    }

    /**
     * The orders, newest first first.
     *
     * @return list<ListOrder>
     */
    private static function orders(): array
    {
        return [
            new ListOrder(RegistrationSort::MinusCreatedAt->value, 'Newest first'),
            new ListOrder(RegistrationSort::CreatedAt->value, 'Oldest first'),
        ];
    }
}
