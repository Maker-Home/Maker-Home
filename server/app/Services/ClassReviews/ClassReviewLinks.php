<?php

declare(strict_types=1);

namespace App\Services\ClassReviews;

use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\ClassReviews\ClassReviewState;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\ClassReviews\ClassReview;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Support\Refusal;
use App\Support\SignIn\LinkSubject;
use App\Support\System\SystemSettings;

/**
 * The single-purpose link that answers one class review (docs/design.md EVT-47, SEC-32): it reads that one
 * review and answers it once. It goes to the person registered, and works while the review is open, so the
 * answer spends it in the answer's own transaction. It opens a page of the frontend with the secret in its
 * query, never its path (LOG-3), and opening it changes nothing. A link is made only in the worker that sends
 * the notice it is in.
 */
final readonly class ClassReviewLinks
{
    /** The path of the frontend's page the link opens. */
    public const string PATH = '/classReviews/open';

    /**
     * @param  SinglePurposeLinkRepository  $links  Issues the link.
     * @param  ClassReviewStanding  $standing  Where a review stands and when it closes.
     * @param  SettingsReader  $settings  The frontend's address.
     */
    public function __construct(
        private SinglePurposeLinkRepository $links,
        private ClassReviewStanding $standing,
        private SettingsReader $settings,
    ) {}

    /**
     * The address of the link of a review, made now; null where no frontend's address is set or the review
     * cannot be answered.
     *
     * @param  ClassReview  $review  The review.
     */
    public function link(ClassReview $review): ?string
    {
        $frontend = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/');
        if ($frontend === '') {
            return null;
        }
        $secret = $this->links->issue(SinglePurposeLinkType::ClassReview, $review->public_id);

        return $secret instanceof Refusal ? null : $frontend.self::PATH.'?secret='.rawurlencode($secret);
    }

    /**
     * A review a link is issued for, with the person registered, whom it goes to.
     *
     * @param  string  $reviewId  The review's public id.
     */
    public function subject(string $reviewId): ?LinkSubject
    {
        $review = ClassReview::query()->where('public_id', $reviewId)->first();
        $registration = $review === null ? null : Registration::query()->whereKey($review->event_registration_id)->first();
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
        $review = ClassReview::query()->where('public_id', $reviewId)->first();

        return $review !== null && $this->standing->stateOf($review) === ClassReviewState::Open;
    }
}
