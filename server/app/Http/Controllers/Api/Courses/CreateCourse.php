<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Requests\Courses\CreateCourseRequest;
use App\Http\Requests\Events\EventAccessFields;
use App\Http\Resources\Courses\Course;
use App\Services\Courses\CourseCertifications;
use App\Services\Courses\CourseResources;
use App\Services\Events\EventAccessPlaces;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make a course (docs/design.md EVT-1, EVT-5, AGE-4): what every class of it will share, its name, its
 * description, its prices, materials fee, length and seats and its lines for the age bands. A value left
 * out is none, and zero is free. A band given no line takes part alone. What a class's registrations open is a usual
 * arrangement too (EVT-34): each area and tool one the caller may see, and left out, no place, a quarter of
 * an hour either side of each meeting, and an outside door that waits for an instructor. What it grants
 * and what it requires before registering are set with it (CERT-1, CERT-5), and so are whether its classes ask
 * for reviews (EVT-47) and the documents it carries (CNT-7).
 */
final readonly class CreateCourse
{
    /**
     * @param  CourseCertifications  $courses  Makes or changes the course with its certifications.
     * @param  CourseResources  $resources  The answer.
     * @param  EventAccessPlaces  $places  The places a class's registrations open, each found and reached.
     */
    public function __construct(
        private CourseCertifications $courses,
        private CourseResources $resources,
        private EventAccessPlaces $places,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateCourseRequest  $request  The course's facts.
     * @return Course|Refusal A refusal: `currencyRefused` naming the price in another currency than the
     *                        organization's; `ageBandUnknown` naming `ageLines` for a line of an age that
     *                        starts no band; `unknownReference` naming the field of a category, an area
     *                        or a tool not on record, retired, or an area or a tool the caller may not see,
     *                        or of a certification not on record, deleted or not the caller's to reach;
     *                        `permissionMissing` naming `grantedCertificationIds` or `refreshedCertificationIds` for a caller who may not
     *                        manage certifications; `invalidArgument` naming the field where it would require
     *                        one it grants; what the documents' check refuses, as a change refuses it.
     *                        Nothing is made where it refuses.
     */
    public function __invoke(CreateCourseRequest $request): Course|Refusal
    {
        $sent = $request->access();
        $access = $sent === null ? null : $this->places->resolve(Caller::of($request), $sent, EventAccessFields::FIELD.'.', null);
        if ($access instanceof Refusal) {
            return $access;
        }
        $course = $this->courses->create(Caller::of($request), $request->course(), $access, $request->grantedCertificationIds(), $request->requiredCertificationIds(), $request->editableFields(), $request->itemIds(), $request->refreshedCertificationIds(), $request->documentIds());

        return $course instanceof Refusal ? $course : $this->resources->course($course, Caller::of($request));
    }
}
