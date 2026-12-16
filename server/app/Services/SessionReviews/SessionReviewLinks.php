<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\SessionReviews\SessionReviewState;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\SessionReviews\SessionReview;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Refusal;
use App\Support\SignIn\LinkSubject;

/**
 * The single-purpose link that answers one session review (docs/design.md EVT-47, SEC-32): it reads that one
 * review and answers it once. It goes to the person registered, and works while the review is open, so the
 * answer spends it in the answer's own transaction. It opens a page of the frontend with the secret in its
 * query, never its path (LOG-3), and opening it changes nothing. A link is made only in the worker that sends
 * the notice it is in.
 */
final readonly class SessionReviewLinks
{
    /** The path of the frontend's page the link opens. */
    public const string PATH = FrontendPaths::SESSION_REVIEW_LINK;

    /**
     * @param  SinglePurposeLinkRepository  $links  Issues the link.
     * @param  SessionReviewStatus  $status  Where a review stands and when it closes.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private SinglePurposeLinkRepository $links,
        private SessionReviewStatus $status,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * The address of the link of a review, made now; null where no first-party frontend is registered or the review
     * cannot be answered.
     *
     * @param  SessionReview  $review  The review.
     */
    public function link(SessionReview $review): ?string
    {
        $frontend = FrontendLinks::of($this->frontendHome);
        if (! $frontend->isSet()) {
            return null;
        }
        $secret = $this->links->issue(SinglePurposeLinkType::SessionReview, $review->public_id);

        return $secret instanceof Refusal ? null : $frontend->to(self::PATH, ['secret' => $secret]);
    }

    /**
     * A review a link is issued for, with the person registered, whom it goes to.
     *
     * @param  string  $reviewId  The review's public id.
     */
    public function subject(string $reviewId): ?LinkSubject
    {
        $review = SessionReview::query()->where('public_id', $reviewId)->first();
        $registration = $review === null ? null : Registration::query()->whereKey($review->registration_id)->first();
        $person = $registration === null ? null : Person::query()->whereKey($registration->person_id)->first();

        return $review === null || $person === null ? null : new LinkSubject($review, $person);
    }

    /**
     * Whether the link of a review still works: the review is open, not answered and not closed.
     *
     * @param  string  $reviewId  The review's public id.
     */
    public function stands(string $reviewId): bool
    {
        $review = SessionReview::query()->where('public_id', $reviewId)->first();

        return $review !== null && $this->status->stateOf($review) === SessionReviewState::Open;
    }
}
