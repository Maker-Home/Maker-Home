<?php

declare(strict_types=1);

namespace App\Services\ClassReviews;

use App\Http\Resources\ClassRequests\ClassSummary;
use App\Http\Resources\ClassReviews\ClassReview as ClassReviewResource;
use App\Http\Resources\ClassReviews\ClassReviewPicture as ClassReviewPictureResource;
use App\Http\Resources\ClassReviews\ClassReviewQuestion as ClassReviewQuestionResource;
use App\Http\Resources\ClassReviews\CourseClassReviewPicture;
use App\Http\Resources\Reference;
use App\Models\ClassReviews\ClassReview;
use App\Models\ClassReviews\ClassReviewPicture;
use App\Models\ClassReviews\ClassReviewQuestion;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventRepository;
use App\Support\Files\PictureAddresses;

/**
 * The answers of class reviews (docs/design.md EVT-47): each with its person, its class and course, its
 * state worked out now, its pictures, and, for the read, its questions with their answers, in a fixed number of statements
 * however many reviews a page holds.
 */
final readonly class ClassReviewResources
{
    /**
     * @param  ClassReviewStatus  $status  Where a review stands and when it closes.
     * @param  EventRepository  $events  Each class's title and first meeting.
     * @param  ClassReviewPictures  $pictures  Each review's pictures.
     * @param  PictureAddresses  $addresses  The URL of each picture.
     */
    public function __construct(
        private ClassReviewStatus $status,
        private EventRepository $events,
        private ClassReviewPictures $pictures,
        private PictureAddresses $addresses,
    ) {}

    /**
     * The answer for one review, with its questions, as its read gives it.
     *
     * @param  ClassReview  $review  The review.
     */
    public function of(ClassReview $review): ClassReviewResource
    {
        return $this->many([$review], true)[0];
    }

    /**
     * The answers for some reviews, in their order.
     *
     * @param  list<ClassReview>  $reviews  The reviews.
     * @param  bool  $withQuestions  Whether each carries its questions, as the read gives them; a list's rows do not.
     * @return list<ClassReviewResource>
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
                $questions[$question->class_review_id][] = new ClassReviewQuestionResource($question->key, $question->text, $question->type, $question->rating, $question->yes, $question->words);
            }
        }

        $pictures = $this->pictures->of(array_map(static fn (ClassReview $review): int => $review->id, $reviews));

        return array_map(function (ClassReview $review) use ($registrations, $people, $courses, $summaries, $questions, $withQuestions, $pictures): ClassReviewResource {
            $person = $people[$registrations[$review->event_registration_id]->person_id ?? 0] ?? null;

            return new ClassReviewResource(
                $review->publicId(),
                $person === null ? null : Reference::of($person),
                $summaries[$review->event_id],
                Reference::of($courses[$review->course_id]),
                $this->status->stateOf($review),
                $review->created_at,
                $this->status->closesAt($review),
                $review->answered_at,
                $withQuestions ? ($questions[$review->id] ?? []) : null,
                $review->quotable,
                $review->quote_answered_at,
                $this->picturesOf($pictures[$review->id] ?? []),
                $review,
            );
        }, $reviews);
    }

    /**
     * Pictures as the answers give them, each at the URL of its own read, which names no review.
     *
     * @param  list<ClassReviewPicture>  $pictures  The pictures, in the order to give them.
     * @return list<ClassReviewPictureResource>
     */
    public function picturesOf(array $pictures): array
    {
        return array_map(fn (ClassReviewPicture $picture): ClassReviewPictureResource => $this->pictureOf($picture), $pictures);
    }

    /**
     * One picture as the answers give it, at the URL of its own read.
     *
     * @param  ClassReviewPicture  $picture  The picture.
     */
    public function pictureOf(ClassReviewPicture $picture): ClassReviewPictureResource
    {
        return ClassReviewPictureResource::of($picture, $this->addresses->ofClassReviewPicture($picture->publicId()));
    }

    /**
     * The approved pictures of the reviews of courses' classes, as a course's answer gives them: for each course
     * the newest first, at most {@see ClassReviewPictures::MOST_ON_COURSE}, each at the URL of its public read
     * under the course, with the class it was taken at, read in a fixed number of statements however many
     * courses are asked.
     *
     * @param  list<Course>  $courses  The courses.
     * @return array<int, list<CourseClassReviewPicture>> By course row key; a course with none is left out.
     */
    public function ofCourses(array $courses): array
    {
        $approved = $this->pictures->approvedOfCourses(array_map(static fn (Course $course): int => $course->id, $courses));
        if ($approved === []) {
            return [];
        }
        $eventKeys = [];
        foreach ($approved as $pairs) {
            foreach ($pairs as $pair) {
                $eventKeys[$pair[1]] = true;
            }
        }
        /** @var list<Event> $events */
        $events = array_values(Event::query()->whereKey(array_keys($eventKeys))->get()->all());
        $summaries = $this->summariesOf($events);
        $found = [];
        foreach ($courses as $course) {
            foreach ($approved[$course->id] ?? [] as [$picture, $eventKey]) {
                if (isset($summaries[$eventKey])) {
                    $found[$course->id][] = new CourseClassReviewPicture($picture->publicId(), $this->addresses->ofCourseClassReviewPicture($course->publicId(), $picture->publicId()), $picture->width, $picture->height, $summaries[$eventKey]);
                }
            }
        }

        return $found;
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
