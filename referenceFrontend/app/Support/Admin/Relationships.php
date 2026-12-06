<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarInstructor;
use App\ApiClient\Guardian;
use App\ApiClient\Person;
use App\ApiClient\PersonReference;
use App\ApiClient\Relationship;
use App\Services\Admin\CurrentPerson;

/**
 * What the signed-in person is to a record a page has read (docs/design.md PRM-15): the relationships an
 * operation may be built in for, worked out from the record alone, so a control the server would answer
 * them is drawn enabled ({@see CurrentPerson::mayCallAs()}). Only what the read shows is
 * counted; the API still refuses what the person may not do.
 */
final class Relationships
{
    /**
     * What the signed-in person is to a person whose record the page read, as the server works it out: the
     * person themselves and nothing else; or one of their guardians (the read lists guardians only while
     * the person is under 18), the payer of their household, or another of its people, an adult of it
     * only where the signed-in person's recorded date of birth says so ({@see CurrentPerson::householdRelationship()}).
     *
     * @param  Person  $person  The person, as the page read them.
     * @param  CurrentPerson  $caller  The signed-in person.
     * @return list<Relationship>
     */
    public static function toPerson(Person $person, CurrentPerson $caller): array
    {
        $viewerId = $caller->id();
        if ($viewerId === null) {
            return [];
        }
        if ($person->id === $viewerId) {
            return [Relationship::Own];
        }
        $relationships = [];
        $household = $person->household;
        if ($household !== null && ($household->payer->id === $viewerId || array_any($household->people, static fn (PersonReference $member): bool => $member->id === $viewerId))) {
            $relationships[] = $caller->householdRelationship($household->payer->id);
        }
        if (array_any($person->guardians ?? [], static fn (Guardian $guardian): bool => $guardian->id === $viewerId)) {
            $relationships[] = Relationship::Guardian;
        }

        return $relationships;
    }

    /**
     * What the signed-in person is to an event whose record the page read: one of its instructors, as the
     * read names them.
     *
     * @param  CalendarEvent  $event  The event, as the page read it.
     * @param  ?string  $viewerId  The signed-in person's id; null for nobody.
     * @return list<Relationship>
     */
    public static function toEvent(CalendarEvent $event, ?string $viewerId): array
    {
        return self::named($viewerId, [Relationship::Instructor->value => array_map(static fn (CalendarInstructor $instructor): string => $instructor->id, $event->instructors ?? [])]);
    }

    /**
     * What the signed-in person is to a record with people named on it, by the relationship each name gives:
     * the record's own person (`Own`), its payer, the instructors of a class.
     *
     * @param  ?string  $viewerId  The signed-in person's id; null for nobody.
     * @param  array<string, list<?string>>  $named  The ids of the people the record names, by the value of the relationship they hold.
     * @return list<Relationship>
     */
    public static function named(?string $viewerId, array $named): array
    {
        if ($viewerId === null) {
            return [];
        }
        $relationships = [];
        foreach ($named as $relationship => $ids) {
            if (in_array($viewerId, $ids, true)) {
                $relationships[] = Relationship::from($relationship);
            }
        }

        return $relationships;
    }
}
