<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * A course as readCourse and listCourses answer it, and its picture, for the tests of a course's picture
 * and description on the admin's forms and on the member's side, in placeholder words. A test scripts
 * each through a transport that holds it to the contract.
 */
final class CourseAnswers
{
    /** The etag every course answer here carries, which a form drawn from it sends back. */
    public const string ETAG = '"r69a781824cc8105f0dce0d8d8e1d2e2d"';

    /**
     * A course: by default for everyone, free for members, with no picture, read by a caller who is not
     * on its list of instructors.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults, as the contract names them.
     * @return array<string, mixed>
     */
    public static function course(string $word, array $fields = []): array
    {
        return [
            'etag' => self::ETAG,
            'id' => A::id($word),
            'name' => 'Safety class one',
            'description' => "How to use the sample machine safely.\nBring closed shoes.",
            'descriptionText' => 'How to use the sample machine safely. Bring closed shoes.',
            'pricingLevels' => PricingLevelAnswers::one(['amount' => 0, 'currency' => 'USD'], null, null),
            'lengthSeconds' => 7200,
            'seats' => 6,
            'categories' => [],
            'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'rosterType' => 'standard',
            'rosterTypeDeclared' => true, 'itemIds' => [], 'keepsMaterialsFee' => false,
            'rosterScope' => 'registered',
            'instructorEditableFields' => [],
            'documents' => [],
            'access' => ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []],
            'grantedCertifications' => [],
            'refreshedCertifications' => [],
            'requiredCertifications' => [],
            'instructorCertification' => null,
            'needsMoreInstructors' => false,
            'createdAt' => A::MOMENT,
            'updatedAt' => A::MOMENT,
            'classReviewPictures' => [],
            ...$fields,
        ];
    }

    /**
     * A course's picture, as the course's answer carries it: the URL of its read, with its id, width and height.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $course  The word the course's id is made from.
     * @return array<string, int|string>
     */
    public static function picture(string $word, string $course = 'course'): array
    {
        return ['id' => A::id($word), 'etag' => '"r8e6919cb45aaf2bd9167c2523d23bd0f"', 'url' => 'https://server.example.org/api/v1/courses/'.A::id($course).'/pictures/'.A::id($word), 'width' => 640, 'height' => 360];
    }

    /**
     * What the course is to a caller on its list of instructors, active for it.
     *
     * @return array<string, mixed>
     */
    public static function yoursAsInstructor(): array
    {
        return ['classRequest' => null, 'mayRequest' => false, 'missing' => null, 'instructor' => ['active' => true], 'instructorApplication' => null, 'mayApply' => false];
    }
}
