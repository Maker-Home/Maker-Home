<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Portal\TeachingTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/teaching/{eventId}/meetings/{meetingId}/start`: Start class, on a class's card (docs/design.md
 * POR-12, INS-2): records when the signed-in person started the meeting (`startClass`), and goes back to the
 * card at that meeting ({@see TeachingTime}).
 */
final readonly class StartClass
{
    /**
     * @param  TeachingTime  $time  The person's own time at the meeting.
     */
    public function __construct(
        private TeachingTime $time,
    ) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the card shows.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId): RedirectResponse
    {
        return $this->time->start($request, $eventId, $meetingId);
    }
}
