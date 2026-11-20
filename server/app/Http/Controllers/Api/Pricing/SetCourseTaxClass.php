<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Requests\Pricing\SetCourseTaxClassRequest;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CourseTaxClasses;
use App\Support\Courses\CourseForAudience;
use App\Support\Pricing\LineTypeInPath;
use App\Support\Refusal;

/**
 * Set one of the lines of every class of a course, the seat (`classSeat`) or the materials fee
 * (`materialsFee`), apart in a tax class, or put it back in the class of its type (docs/design.md PAY-66,
 * PAY-67, PAY-72, EVT-1): a class's prices are its course's, and so is the class each of its lines is
 * taxed in, from then on, at every class of the course. Setting it apart in a taxed class takes the advice
 * it was set apart on, which the course's row keeps, so its audit entry carries it. A price already worked
 * out keeps the taxes it was worked out with, and a line already invoiced keeps the class it was priced in.
 *
 * Whether a course's lines are taxed is a decision of the tax table, so it is made under the tax table's
 * permission, `money.taxTable.manage`, with a standing reauthentication, and never by the operations that
 * make or change a course. It answers nothing of the course, to any caller: a caller who may keep the tax
 * table may not read the course, and one who reads it reads it again for its new version.
 */
final readonly class SetCourseTaxClass
{
    /**
     * @param  CourseTaxClasses  $taxClasses  The classes a course's lines are set apart in.
     */
    public function __construct(
        private CourseTaxClasses $taxClasses,
    ) {}

    /**
     * Set it apart.
     *
     * @param  SetCourseTaxClassRequest  $request  The class's key, or null, and the advice.
     * @param  CourseRecord|CourseForAudience  $courseId  The course the path names.
     * @param  LineTypeInPath  $lineType  The type of line the path names.
     * @return ?Refusal Null where it is set, answered with no body. A refusal: `malformed` naming `lineType`
     *                  for a type that is not the seat or the materials fee; `unknownReference` naming
     *                  `taxClassKey` for a key no class has; `malformed` naming `advisedBy` for a taxed class
     *                  with nobody's advice.
     */
    public function __invoke(SetCourseTaxClassRequest $request, CourseRecord|CourseForAudience $courseId, LineTypeInPath $lineType): ?Refusal
    {
        $course = $this->taxClasses->set(CourseForAudience::courseOf($courseId), $lineType->type, $request->taxClassKey(), $request->advisedBy());

        return $course instanceof Refusal ? $course : null;
    }
}
