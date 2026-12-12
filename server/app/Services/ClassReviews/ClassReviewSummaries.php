<?php

declare(strict_types=1);

namespace App\Services\ClassReviews;

use App\Contracts\SettingsReader;
use App\Enums\ClassReviews\ClassReviewQuestionType;
use App\Http\Resources\ClassReviews\ClassReviewComment;
use App\Http\Resources\ClassReviews\ClassReviewFigure;
use App\Http\Resources\ClassReviews\ClassReviewPicture as ClassReviewPictureResource;
use App\Http\Resources\ClassReviews\ClassReviewSummary;
use App\Http\Resources\ClassReviews\ClassReviewSummaryClass;
use App\Http\Resources\Reference;
use App\Models\ClassReviews\ClassReview;
use App\Models\ClassReviews\ClassReviewPicture;
use App\Models\ClassReviews\ClassReviewQuestion;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Support\ClassReviews\ClassReviewSettings;

/**
 * What the reviews of a course's classes say, naming nobody (docs/design.md EVT-47): for each class with a
 * review asked, newest first, how many were asked and answered, and, where at least the organization's
 * fewest were answered, the figures of each question and the words written; and the figures of the course
 * over those classes alone, so a class under the fewest tells nothing of who wrote what; and each class's
 * pictures, approved or not, apart from the words. A question is
 * known by its key, with the words it was last asked in. It reads the same few statements however many
 * reviews the course has.
 */
final readonly class ClassReviewSummaries
{
    /**
     * @param  ClassReviewResources  $resources  Each class named with its first meeting.
     * @param  SettingsReader  $settings  The fewest answered reviews a class needs.
     * @param  ClassReviewPictures  $pictures  The pictures of the reviews.
     */
    public function __construct(
        private ClassReviewResources $resources,
        private SettingsReader $settings,
        private ClassReviewPictures $pictures,
    ) {}

    /**
     * The summary of a course's reviews.
     *
     * @param  Course  $course  The course.
     */
    public function of(Course $course): ClassReviewSummary
    {
        $minimum = $this->settings->integer(ClassReviewSettings::INSTRUCTOR_MINIMUM);
        /** @var list<ClassReview> $reviews */
        $reviews = array_values(ClassReview::query()->where('course_id', $course->id)->orderBy('id')->get()->all());
        $byEvent = [];
        foreach ($reviews as $review) {
            $byEvent[$review->event_id][] = $review;
        }
        /** @var list<Event> $events */
        $events = array_values(Event::query()->whereKey(array_keys($byEvent))->get()->all());
        $summaries = $this->resources->summariesOf($events);
        usort($events, static fn (Event $one, Event $other): int => [$summaries[$other->id]->startsAt, $other->id] <=> [$summaries[$one->id]->startsAt, $one->id]);
        $answeredKeys = array_map(static fn (ClassReview $review): int => $review->id, array_values(array_filter($reviews, static fn (ClassReview $review): bool => $review->answered_at !== null)));
        $questionsOf = [];
        foreach (ClassReviewQuestion::query()->whereIn('class_review_id', $answeredKeys)->orderBy('class_review_id')->orderBy('position')->get()->all() as $question) {
            $questionsOf[$question->class_review_id][] = $question;
        }
        $picturesOf = $this->pictures->of(array_map(static fn (ClassReview $review): int => $review->id, $reviews));
        $classes = [];
        $courseQuestions = [];
        $courseAnswered = 0;
        foreach ($events as $event) {
            $asked = $byEvent[$event->id];
            $answered = array_values(array_filter($asked, static fn (ClassReview $review): bool => $review->answered_at !== null));
            $shown = $answered !== [] && count($answered) >= $minimum;
            $questions = [];
            foreach ($answered as $review) {
                foreach ($questionsOf[$review->id] ?? [] as $question) {
                    $questions[] = $question;
                }
            }
            if ($shown) {
                $courseAnswered += count($answered);
                array_push($courseQuestions, ...$questions);
            }
            $classes[] = new ClassReviewSummaryClass($summaries[$event->id], count($asked), count($answered), $shown, $shown ? self::figuresOf($questions) : [], $shown ? self::commentsOf($questions) : [], $this->picturesOfClass($asked, $picturesOf));
        }

        return new ClassReviewSummary(Reference::of($course), $minimum, $courseAnswered, self::figuresOf($courseQuestions), $classes);
    }

    /**
     * The pictures of a class's reviews, approved or not, the newest first, each at the URL of its own read, which names no
     * review, so a picture tells nothing of which review it came with.
     *
     * @param  list<ClassReview>  $reviews  The class's reviews.
     * @param  array<int, list<ClassReviewPicture>>  $picturesOf  The pictures of the course's reviews, by review row key.
     * @return list<ClassReviewPictureResource>
     */
    private function picturesOfClass(array $reviews, array $picturesOf): array
    {
        $pictures = [];
        foreach ($reviews as $review) {
            array_push($pictures, ...($picturesOf[$review->id] ?? []));
        }
        usort($pictures, static fn (ClassReviewPicture $one, ClassReviewPicture $other): int => [$other->created_at, $other->id] <=> [$one->created_at, $one->id]);

        return $this->resources->picturesOf($pictures);
    }

    /**
     * What some answered questions say to each question of a scale or of Yes or No, by key, in the order the
     * questions were first met.
     *
     * @param  list<ClassReviewQuestion>  $questions  The questions of the answered reviews.
     * @return list<ClassReviewFigure>
     */
    public static function figuresOf(array $questions): array
    {
        $tallies = [];
        foreach ($questions as $question) {
            if ($question->type === ClassReviewQuestionType::Text) {
                continue;
            }
            $tally = $tallies[$question->key] ?? ['text' => $question->text, 'type' => $question->type, 'answered' => 0, 'sum' => 0];
            $tally['text'] = $question->text;
            $answer = $question->type === ClassReviewQuestionType::Scale ? $question->rating : ($question->yes === null ? null : ($question->yes ? 1 : 0));
            if ($answer !== null) {
                $tally['answered']++;
                $tally['sum'] += $answer;
            }
            $tallies[$question->key] = $tally;
        }
        $figures = [];
        foreach ($tallies as $key => $tally) {
            $figures[] = new ClassReviewFigure(
                (string) $key,
                $tally['text'],
                $tally['type'],
                $tally['answered'],
                $tally['type'] === ClassReviewQuestionType::Scale && $tally['answered'] > 0 ? round($tally['sum'] / $tally['answered'], 1) : null,
                $tally['type'] === ClassReviewQuestionType::YesNo && $tally['answered'] > 0 ? (int) round($tally['sum'] * 100 / $tally['answered']) : null,
            );
        }

        return $figures;
    }

    /**
     * The words written to each question of words, by key, in the order the questions were first met.
     *
     * @param  list<ClassReviewQuestion>  $questions  The questions of the answered reviews.
     * @return list<ClassReviewComment>
     */
    private static function commentsOf(array $questions): array
    {
        $words = [];
        $texts = [];
        foreach ($questions as $question) {
            if ($question->type !== ClassReviewQuestionType::Text) {
                continue;
            }
            $texts[$question->key] = $question->text;
            $words[$question->key] ??= [];
            if ($question->words !== null) {
                $words[$question->key][] = $question->words;
            }
        }
        $comments = [];
        foreach ($words as $key => $written) {
            $comments[] = new ClassReviewComment((string) $key, $texts[$key], $written);
        }

        return $comments;
    }
}
