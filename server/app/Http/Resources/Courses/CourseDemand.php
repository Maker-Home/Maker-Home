<?php

declare(strict_types=1);

namespace App\Http\Resources\Courses;

/**
 * The demand for a course, as the API gives it (docs/design.md EVT-18, EVT-20, REP-10, CERT-8): numbers
 * and never a name, worked out when asked and never stored. The people who want it are each person with
 * an open request for it and, while no class of it is coming and the setting `classDemandCountsExpiring`
 * is on, each holder due for renewal or expired in a certification it refreshes, each person once. A coming class is a published class of it, not
 * canceled and not private, whose first meeting has not started. It needs a teacher while the people
 * who want it are at or over the setting `classDemandThreshold` and no class of it is coming. Of its last
 * classes that have started, as many as the setting `unmetDemandClasses`, it is not meeting demand where
 * as many as the setting `unmetDemandClassesWaiting` began with a place still on the waiting list.
 * Its open offers to teach are counted, and name no instructor.
 */
final readonly class CourseDemand
{
    /**
     * @param  int  $total  The people who want it, each once.
     * @param  int  $requestCount  The open requests for it.
     * @param  int  $expiringCount  The holders due for renewal or expired in a certification it refreshes, while no class of it is coming; 0 while one is, and while the setting `classDemandCountsExpiring` is off. A holder who also asked is counted here and in the requests, and once in the total.
     * @param  array<string, int>  $weekdays  For each day of the week, `monday` to `sunday`, how many open requests named it, a request that named none counted for every one.
     * @param  array<string, int>  $timesOfDay  For each time of day, `morning`, `afternoon` and `evening`, how many open requests named it, a request that named none counted for every one.
     * @param  int  $waitlistCount  The places standing on the waiting lists of its coming classes.
     * @param  int  $recentClassCount  How many of its last classes that have started are looked at: as many as the setting says, or fewer where it has had fewer.
     * @param  int  $recentClassesWaiting  How many of those began with a place still on the waiting list.
     * @param  ?\DateTimeInterface  $lastTaughtAt  When its last class to start began; null where none has.
     * @param  int  $openOfferCount  The open offers to teach the course itself, from its instructors, and not those for a class of it (EVT-18).
     * @param  bool  $needsTeacher  Whether it needs a teacher.
     * @param  bool  $notMeetingDemand  Whether it is not meeting demand.
     */
    public function __construct(
        public int $total,
        public int $requestCount,
        public int $expiringCount,
        public array $weekdays,
        public array $timesOfDay,
        public int $waitlistCount,
        public int $recentClassCount,
        public int $recentClassesWaiting,
        public ?\DateTimeInterface $lastTaughtAt,
        public int $openOfferCount,
        public bool $needsTeacher,
        public bool $notMeetingDemand,
    ) {}
}
