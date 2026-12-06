<?php

declare(strict_types=1);

namespace App\Services\ClassReviews;

use App\Http\Resources\ClassRequests\ClassSummary;
use App\Http\Resources\ClassReviews\ClassReview as ClassReviewAnswer;
use App\Http\Resources\ClassReviews\ClassReviewQuestion as ClassReviewQuestionAnswer;
use App\Http\Resources\Reference;
use App\Models\ClassReviews\ClassReview;
use App\Models\ClassReviews\ClassReviewQuestion;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;

/**
 * The answers of class reviews (docs/design.md EVT-47): each with its person, its class and course, its
 * state worked out now, and, for the read, its questions with their answers, in a fixed number of statements
 * however many reviews a page holds.
 */
final readonly class ClassReviewAnswers
{
    /**
     * @param  ClassReviewStanding  $standing  Where a review stands and when it closes.
     * @param  EventBook  $events  Each class's title and first meeting.
     */
    public function __construct(
        private ClassReviewStanding $standing,
        private EventBook $events,
    ) {}

    /**
     * The answer for one review, with its questions, as its read gives it.
     *
     * @param  ClassReview  $review  The review.
     */
    public function of(ClassReview $review): ClassReviewAnswer
    {
        return $this->many([$review], true)[0];
    }

    /**
     * The answers for some reviews, in their order.
     *
     * @param  list<ClassReview>  $reviews  The reviews.
     * @param  bool  $withQuestions  Whether each carries its questions, as the read gives them; a list's rows do not.
     * @return list<ClassReviewAnswer>
     */
    public function many(array $reviews, bool $withQuestions = false): array
    {
        if ($reviews === []) {
            return [];
        }
        /** @var array<int, Registration> $registrations */
        $registrations = Registration::query()->whereKey(array_map(static fn (ClassReview $review): int => $review->event_registration_id, $reviews))->get()->keyBy('id')->all();
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))))->get()->keyBy('id')->all();
        /** @var array<int, Event> $events */
        $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (ClassReview $review): int => $review->event_id, $reviews))))->get()->keyBy('id')->all();
        /** @var array<int, Course> $courses */
        $courses = Course::query()->whereKey(array_values(array_unique(array_map(static fn (ClassReview $review): int => $review->course_id, $reviews))))->get()->keyBy('id')->all();
        $summaries = $this->summariesOf(array_values($events));
        $questions = [];
        if ($withQuestions) {
            foreach (ClassReviewQuestion::query()->whereIn('class_review_id', array_map(static fn (ClassReview $review): int => $review->id, $reviews))->orderBy('position')->get()->all() as $question) {
                $questions[$question->class_review_id][] = new ClassReviewQuestionAnswer($question->key, $question->text, $question->type, $question->rating, $question->yes, $question->words);
            }
        }

        return array_map(function (ClassReview $review) use ($registrations, $people, $courses, $summaries, $questions, $withQuestions): ClassReviewAnswer {
            $person = $people[$registrations[$review->event_registration_id]->person_id ?? 0] ?? null;

            return new ClassReviewAnswer(
                $review->publicId(),
                $person === null ? null : Reference::of($person),
                $summaries[$review->event_id],
                Reference::of($courses[$review->course_id]),
                $this->standing->stateOf($review),
                $review->created_at,
                $this->standing->closesAt($review),
                $review->answered_at,
                $withQuestions ? ($questions[$review->id] ?? []) : null,
                $review->quotable,
                $review->quote_answered_at,
            );
        }, $reviews);
    }

    /**
     * Each class named with its title and the start of its first meeting.
     *
     * @param  list<Event>  $events  The classes.
     * @return array<int, ClassSummary> By the events' row keys.
     */
    public function summariesOf(array $events): array
    {
        $meetings = $this->events->meetingsOf($events);
        $rules = $this->events->rulesOfEach($events);
        $summaries = [];
        foreach ($events as $event) {
            $summaries[$event->id] = new ClassSummary($event->publicId(), $rules[$event->id]->title, ($meetings[$event->id] ?? [])[0]->starts_at ?? null);
        }

        return $summaries;
    }
}
