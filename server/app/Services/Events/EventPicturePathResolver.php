<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\PathRecordResolver;
use App\Models\Courses\CoursePicture;
use App\Models\Events\Event;
use App\Models\Events\EventPicture;

/**
 * Resolves `eventPictureId` in a path (docs/design.md SEC-10, EVT-38, EVT-1): the picture the event that
 * comes before it in the path has now, by its public id, so one event's path never reaches another's
 * picture, and a picture since replaced or removed is not found. A class's picture is its course's, by the
 * course picture's id, the id the class's answer carries. Whether the caller may reach it is the operation's to
 * answer, asked next.
 */
final readonly class EventPicturePathResolver implements PathRecordResolver
{
    /**
     * @param  EventPictures  $pictures  The pictures.
     */
    public function __construct(private EventPictures $pictures) {}

    /**
     * The picture an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The event, which comes before it in the path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): EventPicture|CoursePicture|null
    {
        $event = $resolvedBefore['eventId'] ?? null;

        return $event instanceof Event ? $this->pictures->find($event, $value) : null;
    }

    /**
     * The record it is a part of: it narrows to the `eventId` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'eventId';
    }
}
