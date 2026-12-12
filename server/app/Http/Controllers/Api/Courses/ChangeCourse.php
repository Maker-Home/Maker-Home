<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Requests\Courses\ChangeCourseRequest;
use App\Http\Requests\Events\EventAccessFields;
use App\Http\Resources\Courses\Course;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CourseCertifications;
use App\Services\Courses\CourseResources;
use App\Services\Courses\Courses;
use App\Services\Events\EventAccessPlaces;
use App\Support\Api\Caller;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;

/**
 * Change a course (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): only what is sent changes, a value sent as
 * null is taken away, and the lines, where sent, replace the course's whole. Each change of a line is in
 * the audit trail like any other. Its prices, materials fee, length and seats hold for every class of it at
 * once, as its rules do; what a person paid, and a purchase already open, keep their own. What a class's
 * registrations open, where sent, replaces the course's whole, each area and tool one the caller may see
 * (EVT-34) or one already on the course and sent as it stands, which is kept as it stands sent or not, and changes no class already made. What it grants and what it requires before registering,
 * where sent, replace the course's whole (CERT-1, CERT-5), and so do the documents it carries (CNT-7).
 */
final readonly class ChangeCourse
{
    /**
     * @param  CourseCertifications  $courses  Makes or changes the course with its certifications.
     * @param  CourseResources  $resources  The answer.
     * @param  EventAccessPlaces  $places  The places a class's registrations open, each found and reached.
     * @param  Courses  $stored  The usual arrangement the course holds now, whose places the caller may not see a save keeps as they stand.
     */
    public function __construct(
        private CourseCertifications $courses,
        private CourseResources $resources,
        private EventAccessPlaces $places,
        private Courses $stored,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeCourseRequest  $request  What changes.
     * @param  CourseRecord|CourseForAudience  $courseId  The course the path names.
     * @return Course|Refusal A refusal: `currencyRefused` naming the price in another currency than the
     *                        organization's; `ageBandUnknown` naming `ageLines` for a line of an age that
     *                        starts no band; `unknownReference` naming the field of a category, an area
     *                        or a tool not on record, retired, or an area or a tool the caller may not see;
     *                        `eventIncomplete` naming a price cleared that a published class of it needs;
     *                        `unknownReference` naming the field of a certification not on record, deleted or
     *                        not the caller's to reach; `permissionMissing` naming `grantedCertificationIds` or `refreshedCertificationIds`
     *                        for a caller who may not manage certifications; `invalidArgument` naming the field
     *                        where it would require one it grants; `unknownReference` naming `documentIds` for a
     *                        document not on record or retired. Nothing is changed where it refuses.
     */
    public function __invoke(ChangeCourseRequest $request, CourseRecord|CourseForAudience $courseId): Course|Refusal
    {
        $record = CourseForAudience::courseOf($courseId);
        $sent = $request->access();
        $access = null;
        if ($sent !== null) {
            $onRecord = $this->stored->accessOf([$record])[$record->id];
            $resolved = $this->places->resolve(Caller::of($request), $sent, EventAccessFields::FIELD.'.', $onRecord);
            if ($resolved instanceof Refusal) {
                return $resolved;
            }
            $access = $this->places->keep(Caller::of($request), $resolved, $onRecord, EventAccessFields::FIELD.'.');
            if ($access instanceof Refusal) {
                return $access;
            }
        }
        $course = $this->courses->change(Caller::of($request), $record, $request->change(), $access, $request->grantedCertificationIds(), $request->requiredCertificationIds(), $request->editableFields(), $request->documentIds(), $request->itemIds(), $request->refreshedCertificationIds());

        return $course instanceof Refusal ? $course : $this->resources->course($course, Caller::of($request));
    }
}
