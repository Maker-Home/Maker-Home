<?php

declare(strict_types=1);

namespace App\Services\ClassReviews;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\ClassReviews\ClassReviewQuestionType;
use App\Enums\ClassReviews\ClassReviewState;
use App\Enums\EventGround\RegistrationState;
use App\Models\ClassReviews\ClassReview;
use App\Models\ClassReviews\ClassReviewQuestion;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Registrations\Registration;
use App\Services\Notifications\Sequences;
use App\Support\ClassReviews\ClassReviewAnswer;
use App\Support\ClassReviews\ClassReviewSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * Asking for class reviews, answering them and withdrawing a permission to quote (docs/design.md EVT-47).
 *
 * When a class's attendance is handed in and its course asks for reviews, one review is made for each of its
 * registrations confirmed and checked in at a meeting, a person marked Did not complete among them (EVT-10),
 * each with the organization's questions as they stand then, and the sequence of the notice that asks for it
 * is started in the same transaction (NTF-4). A review is keyed on its registration, so a second delivery of
 * the hook makes none. A review is answered once, while it is open, and never changed; every question is
 * optional, and so is the fixed question whether the person's words may be quoted, which the person withdraws
 * later and gives no more. A review's state is worked out from when it was asked, when it was answered and
 * the days a review stays open, and never stored (P6).
 */
final readonly class ClassReviews
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transactions it writes in. Its default connection is asked at each call.
     * @param  SettingsReader  $settings  The questions and the days a review stays open.
     * @param  Sequences  $sequences  Starts the notice that asks for each review.
     * @param  ClockInterface  $clock  The moment now.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SettingsReader $settings,
        private Sequences $sequences,
        private ClockInterface $clock,
    ) {}

    /**
     * Ask the people checked in at a class for a review, where its course asks for reviews and its
     * attendance was handed in: one review for each registration confirmed and checked in at a meeting that
     * has none yet, each asked by the start of the notice's sequence.
     *
     * @param  Event  $event  The class.
     * @return int How many reviews it made now.
     */
    public function askFor(Event $event): int
    {
        return $this->connections->connection()->transaction(function () use ($event): int {
            // The event's row is taken first, so two deliveries of the hook at once ask once.
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->first();
            if ($locked === null || $locked->attendance_submitted_at === null || $locked->course_id === null) {
                return 0;
            }
            $course = Course::query()->whereKey($locked->course_id)->first();
            if ($course === null || ! $course->class_reviews_asked) {
                return 0;
            }
            $questions = ClassReviewSettings::questions($this->settings->structured(ClassReviewSettings::QUESTIONS));
            $asked = ClassReview::query()->where('event_id', $locked->id)->pluck('event_registration_id')->all();
            $registrations = Registration::query()->where('event_id', $locked->id)->whereNotIn('id', $asked)
                ->whereExists(static function (QueryBuilder $checkIns): void {
                    $checkIns->from('event_check_ins')->whereColumn('event_check_ins.event_registration_id', 'event_registrations.id')->whereNotNull('event_check_ins.checked_in_at');
                })->orderBy('id')->get()->all();
            $made = 0;
            foreach ($registrations as $registration) {
                if ($registration->state() !== RegistrationState::Confirmed) {
                    continue;
                }
                $review = new ClassReview(['event_registration_id' => $registration->id, 'event_id' => $locked->id, 'course_id' => $course->id]);
                $review->save();
                foreach ($questions as $position => $question) {
                    (new ClassReviewQuestion(['class_review_id' => $review->id, 'position' => $position, 'key' => $question['key'], 'text' => $question['text'], 'type' => $question['type']]))->save();
                }
                $this->sequences->start(ClassReviewNotices::ASKED, $review->publicId());
                $made++;
            }

            return $made;
        });
    }

    /**
     * The reviews of a class, the first asked first.
     *
     * @param  Event  $event  The class.
     * @return list<ClassReview>
     */
    public function ofClass(Event $event): array
    {
        return array_values(ClassReview::query()->where('event_id', $event->id)->orderBy('id')->get()->all());
    }

    /**
     * When a review closes: the days a review stays open after it was asked.
     *
     * @param  ClassReview  $review  The review.
     */
    public function closesAt(ClassReview $review): CarbonImmutable
    {
        return $review->created_at->addDays($this->settings->integer(ClassReviewSettings::OPEN_DAYS));
    }

    /**
     * Where a review stands now.
     *
     * @param  ClassReview  $review  The review.
     */
    public function stateOf(ClassReview $review): ClassReviewState
    {
        return ClassReviewState::of($review->answered_at !== null, $this->closesAt($review), $this->clock->now());
    }

    /**
     * Answer a review, once, while it is open: each answer by its question's key, every question optional,
     * and whether the person's words may be quoted.
     *
     * @param  ClassReview  $review  The review the path names.
     * @param  list<ClassReviewAnswer>  $answers  The answers given, each to a question of the review, each key once.
     * @param  ?bool  $quotable  Whether the person lets the organization quote their words; null where they did not say.
     * @return ClassReview|Refusal The review as it now stands, or a refusal: `alreadyAnswered`; `reviewClosed`;
     *                             `malformed` for an answer that names no question of the review or does not
     *                             fit its question's type.
     */
    public function submit(ClassReview $review, array $answers, ?bool $quotable): ClassReview|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($review, $answers, $quotable): ClassReview|Refusal {
            $locked = ClassReview::query()->whereKey($review->id)->lockForUpdate()->firstOrFail();
            $state = $this->stateOf($locked);
            if ($state === ClassReviewState::Answered) {
                return new Refusal(RefusalCode::AlreadyAnswered, 'You already sent this review. A review is sent once.', 'The class review was answered already.');
            }
            if ($state === ClassReviewState::Closed) {
                return new Refusal(RefusalCode::ReviewClosed, 'This review has closed, so it can\'t be sent any more.', 'The class review closed unanswered.');
            }
            /** @var array<string, ClassReviewQuestion> $questions */
            $questions = ClassReviewQuestion::query()->where('class_review_id', $locked->id)->get()->keyBy('key')->all();
            foreach ($answers as $index => $answer) {
                $question = $questions[$answer->key] ?? null;
                $fault = $question === null ? 'This is not a question of the review.' : self::faultOf($question->type, $answer);
                if ($fault !== null) {
                    return new Refusal(RefusalCode::Malformed, 'An answer does not fit its question.', 'An answer names no question of the review, or does not fit its question\'s type.', ["answers.{$index}" => $fault]);
                }
            }
            foreach ($answers as $answer) {
                $question = $questions[$answer->key];
                $question->rating = $question->type === ClassReviewQuestionType::Scale ? $answer->rating : null;
                $question->yes = $question->type === ClassReviewQuestionType::YesNo ? $answer->yes : null;
                $question->words = $question->type === ClassReviewQuestionType::Text && $answer->words !== null && trim($answer->words) !== '' ? $answer->words : null;
                $question->save();
            }
            $now = CarbonImmutable::instance($this->clock->now());
            $locked->answered_at = $now;
            if ($quotable !== null) {
                $locked->quotable = $quotable;
                $locked->quote_answered_at = $now;
            }
            $locked->save();

            return $locked;
        });
    }

    /**
     * Withdraw a person's permission to quote the words of their review: it is quotable no more from now. A
     * review not quotable already is answered as it stands, unchanged.
     *
     * @param  ClassReview  $review  The review the path names.
     */
    public function withdrawQuote(ClassReview $review): ClassReview
    {
        return $this->connections->connection()->transaction(function () use ($review): ClassReview {
            $locked = ClassReview::query()->whereKey($review->id)->lockForUpdate()->firstOrFail();
            if ($locked->quotable === true) {
                $locked->quotable = false;
                $locked->quote_answered_at = CarbonImmutable::instance($this->clock->now());
                $locked->save();
            }

            return $locked;
        });
    }

    /**
     * What is wrong with an answer for a question of a type; null where it fits: a rating for a scale, Yes
     * or No for its type, words for a text question, and nothing else.
     *
     * @param  ClassReviewQuestionType  $type  The question's type.
     * @param  ClassReviewAnswer  $answer  The answer.
     */
    private static function faultOf(ClassReviewQuestionType $type, ClassReviewAnswer $answer): ?string
    {
        return match ($type) {
            ClassReviewQuestionType::Scale => $answer->yes !== null || $answer->words !== null ? 'A question on a scale takes a rating alone.' : null,
            ClassReviewQuestionType::YesNo => $answer->rating !== null || $answer->words !== null ? 'A Yes or No question takes yes alone.' : null,
            ClassReviewQuestionType::Text => $answer->rating !== null || $answer->yes !== null ? 'A question of words takes words alone.' : null,
        };
    }
}
