<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Http\Resources\ClassRequests\ClassSummary;
use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * How a certification is refreshed, as a holding names it (docs/design.md CERT-7, CERT-8, CERT-10): its
 * refresher course and the course's next class that is published, not canceled, not private and not
 * started, worked out when asked.
 */
final readonly class CertificationRefresher
{
    /**
     * @param  Reference  $course  The refresher course.
     * @param  ?ClassSummary  $nextClass  Its next class, the one whose first meeting starts first; null where none is scheduled.
     */
    public function __construct(
        #[References('course')] public Reference $course,
        public ?ClassSummary $nextClass,
    ) {}
}
