<?php

declare(strict_types=1);

namespace App\Http\Resources\Programs;

use App\Support\Contract\Example;

/**
 * The demand for a program, as the API gives it (EVT-18, EVT-20, REP-10, CERT-8): numbers
 * and never a name, worked out when asked and never stored. The people who want it are each person with
 * an open request for it and, while no session of it is coming and the setting `demandCountsExpiring`
 * is on, each holder due for renewal or expired in a certification it refreshes, each person once. A coming session is a published session of it, not
 * canceled and not private, that has not started. It needs a teacher while the people
 * who want it are at or over the setting `demandThreshold` and no session of it is coming. Of its last
 * sessions that have started, as many as the setting `unmetDemandSessions`, it has unmet demand where
 * as many as the setting `unmetDemandSessionsWaiting` began with a place still on the waiting list.
 * Its open offers to teach are counted, and name no instructor.
 */
#[Example(['total' => 6, 'requestCount' => 4, 'expiringCount' => 2, 'weekdays' => ['monday' => 1, 'tuesday' => 2, 'wednesday' => 1, 'thursday' => 1, 'friday' => 0, 'saturday' => 4, 'sunday' => 3], 'timesOfDay' => ['morning' => 1, 'afternoon' => 3, 'evening' => 4], 'waitlistCount' => 3, 'recentSessionCount' => 3, 'recentSessionsWaiting' => 1, 'openOfferCount' => 0, 'needsTeacher' => false, 'unmetDemand' => true])]
final readonly class ProgramDemand
{
    /**
     * @param  int  $total  The people who want it, each once.
     * @param  int  $requestCount  The open requests for it.
     * @param  int  $expiringCount  The holders due for renewal or expired in a certification it refreshes, while no session of it is coming; 0 while one is, and while the setting `demandCountsExpiring` is off. A holder who also asked is counted here and in the requests, and once in the total.
     * @param  array<string, int>  $weekdays  For each day of the week, `monday` to `sunday`, how many open requests named it, a request that named none counted for every one.
     * @param  array<string, int>  $timesOfDay  For each time of day, `morning`, `afternoon` and `evening`, how many open requests named it, a request that named none counted for every one.
     * @param  int  $waitlistCount  The places standing on the waiting lists of its coming sessions.
     * @param  int  $recentSessionCount  How many of its last sessions that have started are looked at: as many as the setting says, or fewer where it has had fewer.
     * @param  int  $recentSessionsWaiting  How many of those began with a place still on the waiting list.
     * @param  int  $openOfferCount  The open offers to teach the program itself, from its instructors, and not those for a session of it (EVT-18).
     * @param  bool  $needsTeacher  Whether it needs a teacher.
     * @param  bool  $unmetDemand  Whether it has unmet demand.
     */
    public function __construct(
        public int $total,
        public int $requestCount,
        public int $expiringCount,
        public array $weekdays,
        public array $timesOfDay,
        public int $waitlistCount,
        public int $recentSessionCount,
        public int $recentSessionsWaiting,
        public int $openOfferCount,
        public bool $needsTeacher,
        public bool $unmetDemand,
    ) {}
}
