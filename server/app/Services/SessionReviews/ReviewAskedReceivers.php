<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Contracts\Notifications\SequenceReceivers;
use App\Enums\SessionReviews\SessionReviewState;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\SessionReviews\SessionReview;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\PublicId;

/**
 * Who a step of the sequence that asks for a session review tells (docs/design.md EVT-47, NTF-4): the person
 * registered, with their name, the class, the day it started, the day the review closes, the
 * review's id, and a single-purpose link that opens that one review, made now ({@see SessionReviewLinks}). It
 * gives nobody once the review was answered or closed, or where no link can be made, so the sequence stops
 * there.
 */
final readonly class ReviewAskedReceivers implements SequenceReceivers
{
    /**
     * @param  SessionReviewStatus  $status  Where a review stands and when it closes.
     * @param  SessionReviewLinks  $links  The link each message carries.
     * @param  SessionRepository  $sessions  The session's title.
     * @param  SessionDays  $days  The organization's day of a moment.
     */
    public function __construct(
        private SessionReviewStatus $status,
        private SessionReviewLinks $links,
        private SessionRepository $sessions,
        private SessionDays $days,
    ) {}

    /**
     * The person registered, while the review is open.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  PublicId  $subjectId  The review's public id.
     * @return list<NotificationTarget>
     */
    #[\Override]
    public function getTargets(NotificationSequence $sequence, PublicId $subjectId): array
    {
        $review = SessionReview::query()->where('public_id', $subjectId->value)->first();
        if ($review === null || $this->status->stateOf($review) !== SessionReviewState::Open) {
            return [];
        }
        $registration = Registration::query()->whereKey($review->registration_id)->first();
        $person = $registration === null ? null : Person::query()->whereKey($registration->person_id)->first();
        $session = Session::query()->whereKey($review->session_id)->first();
        $link = $this->links->link($review);
        if ($person === null || $session === null || $link === null) {
            return [];
        }

        return [new NotificationTarget(Recipient::person($person), [
            'name' => $person->display_name,
            'class' => $this->sessions->rulesOf($session)->title,
            'day' => $this->days->local($session->starts_at)->format('l j F'),
            'closesOn' => $this->days->local($this->status->closesAt($review))->format('l j F'),
            'sessionReviewId' => $review->public_id,
        ], ['link' => $link])];
    }
}
