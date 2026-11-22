<?php

declare(strict_types=1);

namespace App\Support\Certifications;

use App\Enums\Certifications\RenewalMethod;
use App\Models\Areas\Area;
use App\Models\Courses\Course;
use App\Models\Documents\Document;
use App\Support\Requirements\RequirementToSet;

/**
 * What a change of a certification changes (docs/design.md CERT-1, CERT-6, CERT-7, CERT-12, CERT-15): each field
 * null where it is not sent, and a flag for each that may be set to none, which says whether it is sent.
 */
final readonly class CertificationChange
{
    /**
     * @param  ?string  $name  The new name; null where it is not sent.
     * @param  ?string  $description  The new description; null where it is not sent.
     * @param  bool  $changesArea  Whether the area is sent.
     * @param  ?Area  $area  The new area, not retired and locked; null for none, or where it is not sent.
     * @param  bool  $changesValidity  Whether the validity period is sent.
     * @param  ?int  $validityDays  The new validity period in days; null for none, or where it is not sent.
     * @param  ?int  $renewalOpensDays  The new days before a period ends that renewal opens; null where it is not sent.
     * @param  ?int  $renewableDaysAfterExpiry  The new days after a period ends it can be renewed; null where it is not sent.
     * @param  ?list<RenewalMethod>  $renewalMethods  The new ways it is renewed; null where they are not sent.
     * @param  bool  $changesCourse  Whether the course that grants it is sent.
     * @param  ?Course  $course  The new course that grants it; null for none, or where it is not sent.
     * @param  bool  $changesRefresherCourse  Whether the course that refreshes it is sent.
     * @param  ?Course  $refresherCourse  The new course that refreshes it; null for none, or where it is not sent.
     * @param  ?bool  $grantedByHand  Whether it may now be granted by hand; null where it is not sent.
     * @param  ?bool  $requiresIdCheck  Whether it now requires an identity check; null where it is not sent.
     * @param  ?bool  $removesFromCourseChannel  Whether it now removes people from its course's channel; null where it is not sent.
     * @param  ?list<Document>  $documents  The documents it carries, whole, in order, each checked as the caller may name it; null where they are not sent.
     * @param  ?list<RequirementToSet>  $requirements  What a person must have before it is granted to them, whole, in order, each checked; null where they are not sent.
     */
    public function __construct(
        public ?string $name = null,
        public ?string $description = null,
        public bool $changesArea = false,
        public ?Area $area = null,
        public bool $changesValidity = false,
        public ?int $validityDays = null,
        public ?int $renewalOpensDays = null,
        public ?int $renewableDaysAfterExpiry = null,
        public ?array $renewalMethods = null,
        public bool $changesCourse = false,
        public ?Course $course = null,
        public bool $changesRefresherCourse = false,
        public ?Course $refresherCourse = null,
        public ?bool $grantedByHand = null,
        public ?bool $requiresIdCheck = null,
        public ?bool $removesFromCourseChannel = null,
        public ?array $documents = null,
        public ?array $requirements = null,
    ) {}
}
