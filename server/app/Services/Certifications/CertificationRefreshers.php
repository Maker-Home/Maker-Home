<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Http\Resources\Certifications\CertificationRefresher;
use App\Http\Resources\ClassRequests\ClassSummary;
use App\Http\Resources\Courses\CourseSummary;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Services\ClassRequests\ClassRequestReader;
use App\Services\Events\EventBook;

/**
 * The refresher of each certification, with the refresher course's next class (docs/design.md CERT-7,
 * CERT-8, CERT-10): what a holding answers and what the notices of expiry name. The next class is read as
 * class requests read a course's coming class, once for each refresher course asked about, and its first
 * meeting with the events part's own read.
 */
final readonly class CertificationRefreshers
{
    /**
     * @param  ClassRequestReader  $classes  A course's coming class.
     * @param  EventBook  $events  A class's meetings.
     */
    public function __construct(
        private ClassRequestReader $classes,
        private EventBook $events,
    ) {}

    /**
     * The refresher of each of some certifications.
     *
     * @param  list<Certification>  $certifications  The certifications, saved.
     * @return array<int, CertificationRefresher> By the certifications' row keys; one with no refresher course is left out.
     */
    public function of(array $certifications): array
    {
        $courseKeys = array_values(array_unique(array_filter(array_map(static fn (Certification $certification): ?int => $certification->refresher_course_id, $certifications))));
        if ($courseKeys === []) {
            return [];
        }
        $courses = Course::query()->whereKey($courseKeys)->get()->keyBy('id')->all();
        $coming = [];
        foreach ($courseKeys as $courseKey) {
            $event = $this->classes->comingClassOf($courseKey);
            if ($event instanceof Event) {
                $coming[$courseKey] = $event;
            }
        }
        $meetings = $this->events->meetingsOf(array_values($coming));
        $refreshers = [];
        foreach ($certifications as $certification) {
            $course = $certification->refresher_course_id === null ? null : ($courses[$certification->refresher_course_id] ?? null);
            if (! $course instanceof Course) {
                continue;
            }
            $event = $coming[$course->id] ?? null;
            $refreshers[$certification->id] = new CertificationRefresher(
                new CourseSummary($course->publicId(), $course->name),
                $event === null ? null : new ClassSummary($event->publicId(), $course->name, ($meetings[$event->id] ?? [])[0]->starts_at ?? null),
            );
        }

        return $refreshers;
    }
}
