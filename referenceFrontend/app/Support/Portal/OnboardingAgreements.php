<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\Course;
use App\ApiClient\PersonAgreement;
use App\ApiClient\Refusal;
use Illuminate\Http\Request;

/**
 * The agreements onboarding asks of a person (docs/design.md MEM-22, AGR-4, AGR-5): the liability waiver,
 * as the person's read marks it (`waiver`), and each document that must be signed that the course the
 * tool was opened for carries (`documents`, `mustBeSigned`). Opened with no course, the waiver alone. Any
 * other agreement the person's read lists is not asked here, so it is neither offered nor counted.
 */
final readonly class OnboardingAgreements
{
    /**
     * Of a person's agreements, those onboarding asks, in the read's order.
     *
     * @param  list<PersonAgreement>  $agreements  Where the person stands in each agreement, as read.
     * @param  ?Course  $course  The course the tool was opened for; null for none.
     * @return list<PersonAgreement>
     */
    public static function asked(array $agreements, ?Course $course): array
    {
        $ofCourse = [];
        foreach ($course->documents ?? [] as $document) {
            if ($document->mustBeSigned) {
                $ofCourse[$document->id] = true;
            }
        }

        return array_values(array_filter($agreements, static fn (PersonAgreement $agreement): bool => $agreement->waiver || isset($ofCourse[$agreement->documentId])));
    }

    /**
     * The course a step's form was opened for, as its address names it ({@see OnboardingFrom}); null where
     * it names none, or the course cannot be read, so the form then asks the waiver alone, as the person's
     * page does where it draws the course's refusal.
     *
     * @param  ApiClient  $api  The API.
     * @param  Request  $request  The request.
     */
    public static function courseOf(ApiClient $api, Request $request): ?Course
    {
        $courseId = OnboardingFrom::query($request)[OnboardingFrom::COURSE] ?? null;
        if ($courseId === null) {
            return null;
        }
        $course = $api->readCourse($courseId);

        return $course instanceof Refusal ? null : $course;
    }
}
