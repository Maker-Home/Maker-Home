<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\EventGround\MeetingAttendance;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\EventNoShow;

/**
 * Which meetings hold attendance (docs/design.md EVT-9): a check-in, one waiting on the waiver among them,
 * or a no-show mark, answered to the events part in two statements however many meetings are asked.
 */
final readonly class MeetingAttendanceReader implements MeetingAttendance
{
    /**
     * Of some meetings, those that hold attendance.
     *
     * @param  list<int>  $meetingKeys  The meetings' row keys.
     * @return list<int>
     */
    #[\Override]
    public function holdingAttendance(array $meetingKeys): array
    {
        if ($meetingKeys === []) {
            return [];
        }
        $held = array_map(intval(...), array_merge(
            EventCheckIn::query()->whereIn('event_meeting_id', $meetingKeys)->distinct()->pluck('event_meeting_id')->all(),
            EventNoShow::query()->whereIn('event_meeting_id', $meetingKeys)->distinct()->pluck('event_meeting_id')->all(),
        ));

        return array_values(array_filter($meetingKeys, static fn (int $key): bool => in_array($key, $held, true)));
    }
}
