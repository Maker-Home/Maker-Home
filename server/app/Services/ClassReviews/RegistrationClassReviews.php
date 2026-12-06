<?php

declare(strict_types=1);

namespace App\Services\ClassReviews;

use App\Http\Resources\Registrations\RegistrationClassReview;
use App\Models\ClassReviews\ClassReview;

/**
 * The class review each of some registrations was asked for (docs/design.md EVT-47), as a registration's
 * answer carries it, read for them all in one statement.
 */
final readonly class RegistrationClassReviews
{
    /**
     * @param  ClassReviewStanding  $standing  Where a review stands and when it closes.
     */
    public function __construct(private ClassReviewStanding $standing) {}

    /**
     * The review of each registration that has one.
     *
     * @param  list<int>  $registrationKeys  The registrations' row keys.
     * @return array<int, RegistrationClassReview> By the registration's row key; one with no review is left out.
     */
    public function of(array $registrationKeys): array
    {
        if ($registrationKeys === []) {
            return [];
        }
        $found = [];
        foreach (ClassReview::query()->whereIn('event_registration_id', $registrationKeys)->get()->all() as $review) {
            $found[$review->event_registration_id] = new RegistrationClassReview($review->publicId(), $this->standing->stateOf($review), $this->standing->closesAt($review), $review->quotable);
        }

        return $found;
    }
}
