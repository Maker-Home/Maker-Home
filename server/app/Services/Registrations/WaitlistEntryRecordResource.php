<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\EventWaitlistEntries\ReadEventWaitlistEntry;
use App\Http\Resources\Registrations\WaitlistEntry as WaitlistEntryResource;
use App\Models\Events\Event;
use App\Models\Registrations\EventWaitlistEntry;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A place on an event's waitlist as its read gives it to the caller, built again under its row's lock, for
 * the check of a write's `If-Match` (docs/design.md API-26, EVT-31): what {@see ReadEventWaitlistEntry}
 * answers that caller, and nothing to a caller without the permission the read declares for it
 * ({@see ReadPermission}). Its event's row is locked first, as leaving the waitlist locks it, and then the
 * place's.
 */
final readonly class WaitlistEntryRecordResource implements PathRecordResource
{
    /** The path parameter that names a place on a waitlist. */
    public const string PARAMETER = 'eventWaitlistEntryId';

    /**
     * @param  WaitlistResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares for the place.
     */
    public function __construct(
        private WaitlistResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the place the path names, and answer it as its read would; nothing where the read would refuse
     * the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the place among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?WaitlistEntryResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof EventWaitlistEntry || ! $this->reads->isGrantedFor($caller, ReadEventWaitlistEntry::class, $named)) {
            return null;
        }
        Event::query()->whereKey($named->event_id)->lockForUpdate()->first();
        $locked = EventWaitlistEntry::query()->whereKey($named->id)->lockForUpdate()->first();

        return $locked === null ? null : $this->resources->read($locked, $caller);
    }
}
