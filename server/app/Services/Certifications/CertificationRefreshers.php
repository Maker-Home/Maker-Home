<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Http\Resources\Certifications\CertificationRefresher;
use App\Http\Resources\Courses\CourseSummary;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Services\ClassRequests\NextClasses;

/**
 * The refresher of each certification, with the refresher course's next class (docs/design.md CERT-7,
 * CERT-8, CERT-10): what a holding answers and what the notices of expiry name. The next class is the one
 * a course's own answer gives ({@see NextClasses}), read once for all the refresher courses asked about.
 */
final readonly class CertificationRefreshers
{
    /**
     * @param  NextClasses  $next  Each refresher course's next class.
     */
    public function __construct(private NextClasses $next) {}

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
        $next = $this->next->of(array_values($courses));
        $refreshers = [];
        foreach ($certifications as $certification) {
            $course = $certification->refresher_course_id === null ? null : ($courses[$certification->refresher_course_id] ?? null);
            if (! $course instanceof Course) {
                continue;
            }
            $refreshers[$certification->id] = new CertificationRefresher(new CourseSummary($course->publicId(), $course->name), $next[$course->id] ?? null);
        }

        return $refreshers;
    }
}
