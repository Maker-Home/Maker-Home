<?php

declare(strict_types=1);

namespace App\Http\Resources\Tools;

use App\Enums\Access\AccessReason;
use App\Http\Resources\Areas\AreaSummary;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Courses\CourseSummary;
use App\Support\Access\CertificationShortfall;

/**
 * One thing the caller lacks of what a tool asks for, by certification (docs/design.md CERT-10, ACC-3,
 * P11): a certification not held or expired, or none held of those an area on the way has attached, with
 * a sentence that says what to do.
 */
final readonly class MissingCertification
{
    /**
     * @param  AccessReason  $reason  `certificationMissing` or `certificationExpired`.
     * @param  string  $message  What lacks and what to do about it, one or two sentences.
     * @param  list<CertificationSummary>  $certifications  The certification lacking; or, where any of an area's would do, those, by name, at most 25.
     * @param  ?AreaSummary  $area  The area that asks: the one that marks the certification as required, or whose certifications none is held of; null for one the tool lists.
     * @param  ?CourseSummary  $course  The course that would get it: the one that grants it for one not held, the refresher for one expired; null for none, and where any of an area's would do.
     */
    public function __construct(
        public AccessReason $reason,
        public string $message,
        public array $certifications,
        public ?AreaSummary $area,
        public ?CourseSummary $course,
    ) {}

    /**
     * The answer for what lacks.
     *
     * @param  CertificationShortfall  $shortfall  What the decider found lacking.
     */
    public static function of(CertificationShortfall $shortfall): self
    {
        $certification = $shortfall->certification;
        if ($certification === null) {
            $name = $shortfall->area->name ?? '';

            return new self($shortfall->reason, "To come into {$name} you need one of the certifications used there.", array_map(CertificationSummary::of(...), $shortfall->choices), AreaSummary::of($shortfall->area), null);
        }
        $expired = $shortfall->reason === AccessReason::CertificationExpired;
        $course = $expired ? $certification->refresherCourse : $certification->course;
        $message = $expired ? "Your {$certification->name} certification has expired." : "You need the {$certification->name} certification.";
        $message .= $course === null ? ($expired ? ' Renew it to use this.' : ' Ask an admin how to get it.') : " Take {$course->name} to ".($expired ? 'renew it.' : 'get it.');

        return new self($shortfall->reason, $message, [CertificationSummary::of($certification)], AreaSummary::of($shortfall->area), CourseSummary::of($course));
    }
}
