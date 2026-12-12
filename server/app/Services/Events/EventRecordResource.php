<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Calendar\ReadEvent;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * An event as its read gives it to the caller, built again under its row's lock, for the check of a
 * write's `If-Match` (docs/design.md API-26, API-25, ADM-1): what {@see ReadEvent} answers that caller, the
 * facts that manage it to one who reads every event, and nothing to a caller the read would refuse
 * ({@see ReadPermission}, {@see EventReadResources::readable()}), who so drew no version: a draft or a
 * private event to a caller who does not read every event.
 */
final readonly class EventRecordResource implements PathRecordResource
{
    /** The path parameter that names an event. */
    public const string PARAMETER = 'eventId';

    /**
     * @param  EventReadResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller reaches the event by the permission the read declares.
     */
    public function __construct(
        private EventReadResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the event the path names, after its run's first event where it is a later event of a run, and
     * answer it as its read would; nothing where the read would refuse the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the event among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?CalendarEvent
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Event || ! $this->reads->isGrantedFor($caller, ReadEvent::class, $named)) {
            return null;
        }
        // An event of a run locks its run's first event before itself, the order every write that takes two
        // events of one run takes them in (EventRanges, EventRepeats), so that none meets another reversed.
        if ($named->first_of_run_event_id !== null && $named->first_of_run_event_id !== $named->id) {
            Event::query()->whereKey($named->first_of_run_event_id)->lockForUpdate()->first();
        }
        $locked = Event::query()->whereKey($named->id)->lockForUpdate()->first();

        return $locked === null ? null : $this->resources->readable($locked, $caller);
    }
}
