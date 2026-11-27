<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Enums\Catalogue\Permission;
use App\Http\Controllers\Api\Courses\ReadCourse;
use App\Http\Requests\Pricing\SetCourseTaxClassRequest;
use App\Http\Resources\Courses\Course;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CourseAnswers;
use App\Services\Courses\CourseRecordAnswer;
use App\Services\Courses\CourseTaxClasses;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Api\StandardRefusals;
use App\Support\Courses\CourseForAudience;
use App\Support\Pricing\LineTypeInPath;
use App\Support\Refusal;

/**
 * Set one of the lines of every class of a course, the seat (`classSeat`) or the materials fee
 * (`materialsFee`) of one of its pricing levels (EVT-43), apart in a tax class, or put it back in the class of its type (docs/design.md PAY-66,
 * PAY-67, PAY-72, EVT-1): a class's prices are its course's, and so is the class each of its lines is
 * taxed in, from then on, at every class of the course. Setting it apart in a taxed class takes the advice
 * it was set apart on, which the course's row keeps, so its audit entry carries it. A price already worked
 * out keeps the taxes it was worked out with, and a line already invoiced keeps the class it was priced in.
 *
 * Whether a course's lines are taxed is a decision of the tax table, so it is made under the tax table's
 * permission, `money.taxClass.edit`, with a standing reauthentication, and never by the operations that
 * make or change a course. It is made from the course as the caller read it, with the tag of that read, and
 * answers the course as reading it now gives it to the caller, with its new tag, so a client saves again
 * without reading (API-26). A keeper of the tax table the course's read does not give it to is refused for the
 * permission to view courses before anything is looked for (SEC-10), since a write takes only what its caller
 * is given.
 */
final readonly class SetCourseTaxClass
{
    /**
     * @param  CourseTaxClasses  $taxClasses  The classes a course's lines are set apart in.
     * @param  CourseRecordAnswer  $courses  Whether reading the course gives it to the caller.
     * @param  CourseAnswers  $answers  The course as reading it gives it to the caller.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the course's read declares, for the course.
     */
    public function __construct(
        private CourseTaxClasses $taxClasses,
        private CourseRecordAnswer $courses,
        private CourseAnswers $answers,
        private ReadPermission $reads,
    ) {}

    /**
     * Set it apart.
     *
     * @param  SetCourseTaxClassRequest  $request  The class's key, or null, and the advice.
     * @param  CourseRecord|CourseForAudience  $courseId  The course the path names.
     * @param  LineTypeInPath  $lineType  The type of line the path names.
     * @return Course|Refusal The course as reading it gives it to the caller now. A refusal:
     *                        `permissionMissing` naming `events.course.view` for a course the caller does not
     *                        read; `notFound` for one gone by the time it is locked; `malformed` naming `lineType` for a type that is
     *                        not the seat or the materials fee; `unknownReference` naming `pricingLevelId`
     *                        for none of its levels, or `malformed` naming it where none is named and it
     *                        offers several; `unknownReference` naming `taxClassKey` for a
     *                        key no class has; `malformed` naming `advisedBy` for a taxed class with nobody's
     *                        advice.
     */
    public function __invoke(SetCourseTaxClassRequest $request, CourseRecord|CourseForAudience $courseId, LineTypeInPath $lineType): Course|Refusal
    {
        $caller = Caller::of($request);
        if (! $this->reads->holdsFor($caller, ReadCourse::class, $courseId)) {
            return RecordPermissions::notPermitted($request, Permission::EventsCourseView);
        }
        if ($this->courses->lockAndAnswer(ResolvedPath::of($request), $caller) === null) {
            return StandardRefusals::notFound();
        }
        $course = CourseForAudience::courseOf($courseId);
        $set = $this->taxClasses->set($course, $request->pricingLevelId(), $lineType->type, $request->taxClassKey(), $request->advisedBy());

        return $set instanceof Refusal ? $set : $this->answers->course($course->refresh(), $caller);
    }
}
