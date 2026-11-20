<?php

declare(strict_types=1);

namespace Tests\Support\Api\NotYetSwept;

/**
 * The writes of the operations in `app/Http/Controllers/Api/Events` that declare nothing yet of the record's
 * version tag, waiting for their sweep ({@see NotYetSweptTable}).
 */
final class Events
{
    /** @var list<string> The operations, by id. */
    public const array OPERATIONS = [
        'cancelEvent',
        'changeEvent',
        'changeEventText',
        'createEvent',
        'publishEvent',
        'removeEventPicture',
        'repeatEvent',
        'scheduleClass',
        'sendEventMessage',
        'setEventAccess',
        'setEventInstructors',
        'setEventMeetings',
        'setEventPicture',
    ];
}
