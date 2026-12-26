<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * A program as readProgram and listPrograms answer it, and its picture, for the tests of a program's picture
 * and description on the admin's forms and on the member's side, in placeholder words. A test scripts
 * each through a transport that holds it to the contract.
 */
final class ProgramAnswers
{
    /** The etag every program answer here carries, which a form drawn from it sends back. */
    public const string ETAG = '"r69a781824cc8105f0dce0d8d8e1d2e2d"';

    /**
     * A program: by default for everyone, free for members, with no picture, read by a caller who is not
     * on its list of instructors.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults, as the contract names them.
     * @return array<string, mixed>
     */
    public static function program(string $word, array $fields = []): array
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
            'rosterTypeDeclared' => true, 'itemIds' => [],
            'rosterScope' => 'registered',
            'instructorEditableFields' => [],
            'documents' => [],
            'access' => ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []],
            'grantedCertifications' => [],
            'refreshedCertifications' => [],
            'requiredCertifications' => [],

            'needsMoreInstructors' => false,
            'createdAt' => A::MOMENT,
            'updatedAt' => A::MOMENT,
            'type' => 'class', 'agreementsAsked' => true, 'registration' => 'here', 'effectiveTerms' => ['registrationClosesSecondsBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false], 'sessionReviewPictures' => [],
            ...$fields,
        ];
    }

    /**
     * A program's picture, as the program's answer carries it: the URL of its read, with its id, width and height.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $program  The word the program's id is made from.
     * @return array<string, int|string>
     */
    public static function picture(string $word, string $program = 'program'): array
    {
        return ['id' => A::id($word), 'etag' => '"r8e6919cb45aaf2bd9167c2523d23bd0f"', 'url' => 'https://server.example.org/api/v1/programs/'.A::id($program).'/pictures/'.A::id($word), 'width' => 640, 'height' => 360];
    }

    /**
     * What the program is to a caller on its list of instructors, active for it.
     *
     * @return array<string, mixed>
     */
    public static function yoursAsInstructor(): array
    {
        return ['sessionRequest' => null, 'mayRequest' => false, 'missing' => null, 'instructor' => ['active' => true], 'instructorApplication' => null, 'mayApply' => false];
    }
}
