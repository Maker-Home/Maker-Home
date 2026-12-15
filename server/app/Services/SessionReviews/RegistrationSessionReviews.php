<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Http\Resources\Registrations\RegistrationSessionReview;
use App\Models\SessionReviews\SessionReview;

/**
 * The session review each of some registrations was asked for (docs/design.md EVT-47), as a registration's
 * answer carries it, read for them all in one statement.
 */
final readonly class RegistrationSessionReviews
{
    /**
     * @param  SessionReviewStatus  $status  Where a review stands and when it closes.
     */
    public function __construct(private SessionReviewStatus $status) {}

    /**
     * The review of each registration that has one.
     *
     * @param  list<int>  $registrationKeys  The registrations' row keys.
     * @return array<int, RegistrationSessionReview> By the registration's row key; one with no review is left out.
     */
    public function of(array $registrationKeys): array
    {
        if ($registrationKeys === []) {
            return [];
        }
        $found = [];
        foreach (SessionReview::query()->whereIn('registration_id', $registrationKeys)->get()->all() as $review) {
            $found[$review->registration_id] = new RegistrationSessionReview($review->publicId(), $this->status->stateOf($review), $this->status->closesAt($review), $review->quotable);
        }

        return $found;
    }
}
