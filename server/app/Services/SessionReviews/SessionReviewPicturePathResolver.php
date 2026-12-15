<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Contracts\PathRecordResolver;
use App\Models\Programs\Program;
use App\Models\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReviewPicture;
use App\Support\Programs\ProgramForAudience;

/**
 * Resolves `sessionReviewPictureId` in a path (docs/design.md EVT-47, SEC-10): a picture by its public id under its
 * own collection; a picture of the review that comes before it; or an approved picture of a review of a class of
 * the program that comes before it, so one record's path never reaches another's picture and a program's path never
 * reaches one not approved. It only joins its own record to the one before it, so the picture is judged as a first
 * record, by its own person, link and program ({@see SessionReviewPicture}).
 */
final readonly class SessionReviewPicturePathResolver implements PathRecordResolver
{
    /** The path parameter that names a picture. */
    public const string PARAMETER = 'sessionReviewPictureId';

    /**
     * @param  SessionReviewPictures  $pictures  The pictures.
     */
    public function __construct(private SessionReviewPictures $pictures) {}

    /**
     * The picture an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The review or the program before it in the path; nothing under its own collection.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SessionReviewPicture
    {
        $review = $resolvedBefore['sessionReviewId'] ?? null;
        if ($review instanceof SessionReview) {
            return $this->pictures->find($review, $value);
        }
        $program = $resolvedBefore['programId'] ?? null;
        if ($program instanceof Program || $program instanceof ProgramForAudience) {
            return $this->pictures->findApproved(ProgramForAudience::programOf($program)->id, $value);
        }

        return $resolvedBefore === [] ? $this->pictures->findAlone($value) : null;
    }

    /**
     * None: it joins its record to the one before it, and is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
