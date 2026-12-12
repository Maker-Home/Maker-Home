<?php

declare(strict_types=1);

namespace App\Services\ClassReviews;

use App\Contracts\Notifications\SequenceReceivers;
use App\Enums\ClassReviews\ClassReviewState;
use App\Models\ClassReviews\ClassReview;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\PublicId;

/**
 * Who a step of the sequence that asks for a class review tells (docs/design.md EVT-47, NTF-4): the person
 * registered, with their name, the class, the day its first meeting started, the day the review closes, the
 * review's id, and a single-purpose link that opens that one review, made now ({@see ClassReviewLinks}). It
 * gives nobody once the review was answered or closed, or where no link can be made, so the sequence stops
 * there.
 */
final readonly class ClassReviewAskedReceivers implements SequenceReceivers
{
    /**
     * @param  ClassReviewStatus  $standing  Where a review stands and when it closes.
     * @param  ClassReviewLinks  $links  The link each message carries.
     * @param  EventRepository  $events  The class's title and its first meeting.
     * @param  EventDays  $days  The organization's day of a moment.
     */
    public function __construct(
        private ClassReviewStatus $standing,
        private ClassReviewLinks $links,
        private EventRepository $events,
        private EventDays $days,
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
        $review = ClassReview::query()->where('public_id', $subjectId->value)->first();
        if ($review === null || $this->standing->stateOf($review) !== ClassReviewState::Open) {
            return [];
        }
        $registration = Registration::query()->whereKey($review->event_registration_id)->first();
        $person = $registration === null ? null : Person::query()->whereKey($registration->person_id)->first();
        $event = Event::query()->whereKey($review->event_id)->first();
        $link = $this->links->link($review);
        if ($person === null || $event === null || $link === null) {
            return [];
        }
        $first = ($this->events->meetingsOf([$event])[$event->id] ?? [])[0] ?? null;

        return [new NotificationTarget(Recipient::person($person), [
            'name' => $person->display_name,
            'class' => $this->events->rulesOf($event)->title,
            'day' => $first === null ? 'a day still to be set' : $this->days->local($first->starts_at)->format('l j F'),
            'closesOn' => $this->days->local($this->standing->closesAt($review))->format('l j F'),
            'classReviewId' => $review->public_id,
        ], ['link' => $link])];
    }
}
