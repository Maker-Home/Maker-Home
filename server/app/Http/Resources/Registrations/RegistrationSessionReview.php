<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\SessionReviews\SessionReviewState;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The session review a registration's person was asked for (EVT-47): its id, where it stands, when it
 * closes, and whether its words may be quoted, which its person may withdraw.
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'answered', 'closesAt' => '2030-05-25T18:00:00Z', 'quotable' => true])]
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
