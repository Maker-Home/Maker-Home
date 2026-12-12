<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PathRecordResolver;
use App\Models\Events\EventMeeting;
use App\Models\Registrations\EventCheckIn;

/**
 * The path parameters of taking attendance (docs/design.md EVT-9, SEC-10): `eventCheckInId`, the check-in
 * the id names, and `meetingId`, the meeting of an event the id names. The layer then asks the permission
 * function about each as a record of its event, which its instructors reach.
 */
final readonly class CheckInPathResolver implements PathRecordResolver
{
    /**
     * @param  string  $parameter  The path parameter it resolves: `eventCheckInId` or `meetingId`.
     */
    public function __construct(private string $parameter) {}

    /**
     * The record an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  What came before it in the path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): EventCheckIn|EventMeeting|null
    {
        return $this->parameter === 'meetingId'
            ? EventMeeting::query()->where('public_id', $value)->first()
            : EventCheckIn::query()->where('public_id', $value)->first();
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
