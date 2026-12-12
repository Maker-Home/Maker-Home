<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\PathRecordResolver;
use App\Models\Events\Event;

/**
 * Resolves `eventId` in a path (docs/design.md SEC-10): an event by its public id, in any state. The
 * admins' operations reach it by their permission for every event; the calendar's own code answers a
 * draft and a private event as not found, and an event for members to a caller outside its audience with
 * that audience named.
 */
final readonly class EventPathResolver implements PathRecordResolver
{
    /**
     * @param  EventRepository  $repository  The events.
     */
    public function __construct(private EventRepository $repository) {}

    /**
     * The event an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Event
    {
        return $this->repository->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
