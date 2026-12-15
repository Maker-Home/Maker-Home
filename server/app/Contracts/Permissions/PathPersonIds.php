<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\PublicId;

/**
 * What the step for records asks of the permissions part about the person a path names (docs/design.md
 * R129, SEC-10, SEC-21): whose a record is, and what the caller would see of them were their role's
 * powers live. So an operation about one person answers a caller who could never be given that person's
 * record exactly as it answers an id that names nobody, whether their powers are live or not, and only a
 * caller whose roles would show it is told that the second factor is needed. A record of a class is given
 * with its person to an instructor of the class, by a permission the relationship `instructor` gives, as
 * the session's roster names each person on it to its instructors (EVT-11). The permissions part binds the
 * one real answer; until it does, a person is their own record and nothing more is seen.
 */
interface PathPersonIds
{
    /**
     * The person a record a path names is about: the person, or the person a record of one person
     * belongs to ({@see RecordOfPerson}). A household is the account of several people, and is about
     * no one person here.
     *
     * @param  object  $record  The record a path id was resolved to.
     * @return ?PublicId Null for a record about no one person.
     */
    public function getPersonId(object $record): ?PublicId;

    /**
     * The person a record a path names is billed to, where it is billed to a person of its own
     * ({@see RecordPaidByPerson}), or a registration whoever registered and paid it for someone else
     * ({@see RecordRegisteredByPerson}): that person sees it as their own, whether or not they are related
     * to the person it is about now.
     *
     * @param  object  $record  The record a path id was resolved to.
     * @return ?PublicId Null for a record billed to nobody of its own.
     */
    public function getPayerId(object $record): ?PublicId;

    /**
     * The visibility classes of one person's fields the caller would see were their role's powers live:
     * those a role they hold gives for everyone, live or not, and those a relationship to the person
     * shows. It stamps no role as used.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person the fields belong to.
     * @return list<VisibilityClass>
     */
    public function visibleClassesWithPowersLive(Caller $caller, PublicId $personId): array;

    /**
     * Whether the caller teaches the class a record a path names is of, by a permission the relationship
     * `instructor` gives, their second factor live or not: the step for records then gives them the
     * record's person, as the session's roster does (EVT-11), and a second factor that is not live is still
     * asked for. A key that calls alone takes the session's check-in so where it is the key of hardware
     * pointed at that class (HW-11).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record a path id was resolved to.
     */
    public function isInstructorOf(Caller $caller, Permission $permission, object $record): bool;
}
