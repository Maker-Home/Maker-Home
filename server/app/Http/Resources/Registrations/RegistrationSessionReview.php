<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\SessionReviews\SessionReviewState;
use App\Support\PublicId;

/**
 * The session review a registration's person was asked for (docs/design.md EVT-47): its id, which the review's
 * page reads, where it stands, when it closes, and whether its words may be quoted, which its person
 * withdraws from the registration's page.
 */
final readonly class RegistrationSessionReview
{
    /**
     * @param  PublicId  $id  The review's id.
     * @param  SessionReviewState  $state  Open, while it may be answered; answered; or closed, unanswered.
     * @param  \DateTimeInterface  $closesAt  When it closes, or closed.
     * @param  ?bool  $quotable  Whether the person lets the organization quote its words; null where they did not answer that.
     */
    public function __construct(
        public PublicId $id,
        public SessionReviewState $state,
        public \DateTimeInterface $closesAt,
        public ?bool $quotable,
    ) {}
}
