<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\Session;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * A session's attendance, for the card of who is registered on the admins' page of it (docs/design.md
 * EVT-9, EVT-10): the way to take it ({@see ShowAttendance}), and when it was submitted. Both come from
 * the read of the session that the page already made (`readSession`), so nothing more is read.
 * The way is drawn where the server says whether the admin may take the attendance (`offered`), and has
 * an address only where it says they may.
 */
final readonly class SessionAttendance
{
    /**
     * @param  UrlGenerator  $urls  The attendance page's address.
     */
    public function __construct(
        private UrlGenerator $urls,
    ) {}

    /**
     * The session's attendance, for the card.
     *
     * @param  Session  $managed  The session, as readSession answers it.
     * @return array{offered: bool, take: ?string, submittedAt: ?\DateTimeImmutable} `offered` is false
     *                                                                               where the server does not
     *                                                                               say; `take` is the
     *                                                                               attendance page's address,
     *                                                                               or null where the admin
     *                                                                               may not take it.
     */
    public function of(Session $managed): array
    {
        return [
            'offered' => $managed->mayTakeAttendance !== null,
            'take' => $managed->mayTakeAttendance === true ? $this->urls->route('admin.sessions.attendance', ['sessionId' => $managed->id]) : null,
            'submittedAt' => $managed->attendanceSubmittedAt,
        ];
    }
}
