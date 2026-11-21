<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The calls of the server that declare nothing yet of the record's version tag and that a press of the
 * frontend makes first, before a call that takes the tag (docs/design.md API-26, {@see RecordTagWalk}): each by
 * the generated client's name for it, with the record it makes or answers and the server's area whose sweep
 * declares it and so takes the row out. The walk counts a tag taken from the answer of a call listed here as
 * taken from a call that made the record, as it will once the server declares it. A row whose call the server
 * declares already fails, so the table only shrinks.
 */
final class NotYetSwept
{
    /** @var array<string, array{record: string, sweep: string}> Each call, by its name, with its record and its sweep. */
    public const array CALLS = [
        'acceptWaitlistOffer' => ['record' => 'purchase', 'sweep' => 'Registrations'],
        'changeItem' => ['record' => 'item', 'sweep' => 'Items'],
        'createCourse' => ['record' => 'course', 'sweep' => 'Courses'],
        'createEvent' => ['record' => 'event', 'sweep' => 'Events'],
        'createItem' => ['record' => 'item', 'sweep' => 'Items'],
        'startEventPurchase' => ['record' => 'purchase', 'sweep' => 'Registrations'],
    ];

    /**
     * The calls listed, by name.
     *
     * @return list<string>
     */
    public static function calls(): array
    {
        return array_keys(self::CALLS);
    }
}
