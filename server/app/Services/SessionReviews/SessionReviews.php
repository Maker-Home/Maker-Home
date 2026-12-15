<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SessionReviews\SessionReviewQuestionType;
use App\Enums\SessionReviews\SessionReviewState;
use App\Enums\Sessions\RegistrationState;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReviewQuestion;
use App\Models\Sessions\Session;
use App\Services\Notifications\Sequences;
use App\Services\Sessions\SessionTermsReader;
use App\Support\Refusal;
use App\Support\SessionReviews\SessionReviewAnswer;
use App\Support\SessionReviews\SessionReviewSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * Asking for session reviews, answering them and withdrawing a permission to quote (docs/design.md EVT-47).
 *
 * When a session's attendance is handed in and its program asks for reviews, one review is made for each of its
 * registrations confirmed and checked in, a person marked Did not complete among them (EVT-10),
 * each with the organization's questions as they stand then, and the sequence of the notice that asks for it
 * is started in the same transaction (NTF-4). A review is keyed on its registration, so a second delivery of
 * the hook makes none. A review is answered once, while it is open, and never changed; every question is
 * optional, and so is the fixed question whether the person's words may be quoted, which the person withdraws
 * later and gives no more. Where a review stands is {@see SessionReviewStatus}'s.
 */
final readonly class SessionReviews
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transactions it writes in. Its default connection is asked at each call.
     * @param  SettingsReader  $settings  The questions and the days a review stays open.
     * @param  Sequences  $sequences  Starts the notice that asks for each review.
     * @param  SessionReviewStatus  $status  Where a review stands and when it closes.
     * @param  ClockInterface  $clock  The moment now.
     * @param  SessionTermsReader  $terms  Whether a program asks for reviews, its own yes or no or the setting's.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SettingsReader $settings,
        private Sequences $sequences,
        private SessionReviewStatus $status,
        private ClockInterface $clock,
        private SessionTermsReader $terms,
    ) {}

    /**
     * Ask the people checked in at a class for a review, where its program asks for reviews (its own yes or
     * no, or the organization's setting where it states none) and its attendance was handed in: one review for each registration confirmed and checked in that
     * has none yet, each asked by the start of the notice's sequence.
     *
     * @param  Session  $session  The class.
     * @return int How many reviews it made now.
     */
    public function askFor(Session $session): int
    {
        return $this->connections->connection()->transaction(function () use ($session): int {
            // The session's row is taken first, so two deliveries of the hook at once ask once.
            $locked = Session::query()->whereKey($session->id)->lockForUpdate()->first();
            if ($locked === null || $locked->attendance_submitted_at === null) {
                return 0;
            }
            $program = Program::query()->whereKey($locked->program_id)->first();
            // A program that states nothing of its own follows the organization's setting (P6: derived here).
            if ($program === null || ! $this->terms->reviewsAsked($program->reviews_asked)) {
                return 0;
            }
            $questions = SessionReviewSettings::questions($this->settings->structured(SessionReviewSettings::QUESTIONS));
            $asked = SessionReview::query()->where('session_id', $locked->id)->pluck('registration_id')->all();
            $registrations = Registration::query()->where('session_id', $locked->id)->whereNotIn('id', $asked)
                ->whereExists(static function (QueryBuilder $checkIns): void {
                    $checkIns->from('check_ins')->whereColumn('check_ins.registration_id', 'registrations.id')->whereNotNull('check_ins.checked_in_at');
                })->orderBy('id')->get()->all();
            $made = 0;
            foreach ($registrations as $registration) {
                if ($registration->state() !== RegistrationState::Confirmed) {
                    continue;
                }
                $review = new SessionReview(['registration_id' => $registration->id, 'session_id' => $locked->id, 'program_id' => $program->id]);
                $review->save();
                foreach ($questions as $position => $question) {
                    (new SessionReviewQuestion(['session_review_id' => $review->id, 'position' => $position, 'key' => $question['key'], 'text' => $question['text'], 'type' => $question['type']]))->save();
                }
                $this->sequences->start(SessionReviewNotices::ASKED, $review->publicId());
                $made++;
            }

            return $made;
        });
    }

    /**
     * The reviews of a class, the first asked first.
     *
     * @param  Session  $session  The class.
     * @return list<SessionReview>
     */
    public function ofClass(Session $session): array
    {
        return array_values(SessionReview::query()->where('session_id', $session->id)->orderBy('id')->get()->all());
    }

    /**
     * Answer a review, once, while it is open: each answer by its question's key, every question optional,
     * and whether the person's words may be quoted.
     *
     * @param  SessionReview  $review  The review the path names.
     * @param  list<SessionReviewAnswer>  $answers  The answers given, each to a question of the review, each key once.
     * @param  ?bool  $quotable  Whether the person lets the organization quote their words; null where they did not say.
     * @return SessionReview|Refusal The review as it now stands, or a refusal: `alreadyAnswered`; `reviewClosed`;
     *                               `invalidArgument` for an answer that names no question of the review or does not
     *                               fit its question's type.
     */
    public function submit(SessionReview $review, array $answers, ?bool $quotable): SessionReview|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($review, $answers, $quotable): SessionReview|Refusal {
            $locked = SessionReview::query()->whereKey($review->id)->lockForUpdate()->firstOrFail();
            $state = $this->status->stateOf($locked);
            if ($state === SessionReviewState::Answered) {
                return new Refusal(RefusalCode::AlreadyAnswered, 'You already sent this review. A review is sent once.', 'The session review was answered already.');
            }
            if ($state === SessionReviewState::Closed) {
                return new Refusal(RefusalCode::ReviewClosed, 'This review has closed, so it can\'t be sent any more.', 'The session review closed unanswered.');
            }
            /** @var array<string, SessionReviewQuestion> $questions */
            $questions = SessionReviewQuestion::query()->where('session_review_id', $locked->id)->get()->keyBy('key')->all();
            foreach ($answers as $index => $answer) {
                $question = $questions[$answer->key] ?? null;
                $fault = $question === null ? 'This is not a question of the review.' : self::faultOf($question->type, $answer);
                if ($fault !== null) {
                    return new Refusal(RefusalCode::InvalidArgument, 'An answer does not fit its question.', 'An answer names no question of the review, or does not fit its question\'s type.', ["answers.{$index}" => $fault]);
                }
            }
            foreach ($answers as $answer) {
                $question = $questions[$answer->key];
                $question->rating = $question->type === SessionReviewQuestionType::Scale ? $answer->rating : null;
                $question->yes = $question->type === SessionReviewQuestionType::YesNo ? $answer->yes : null;
                $question->words = $question->type === SessionReviewQuestionType::Text && $answer->words !== null && trim($answer->words) !== '' ? $answer->words : null;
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
     * @param  SessionReview  $review  The review the path names.
     */
    public function withdrawQuote(SessionReview $review): SessionReview
    {
        return $this->connections->connection()->transaction(function () use ($review): SessionReview {
            $locked = SessionReview::query()->whereKey($review->id)->lockForUpdate()->firstOrFail();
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
     * @param  SessionReviewQuestionType  $type  The question's type.
     * @param  SessionReviewAnswer  $answer  The answer.
     */
    private static function faultOf(SessionReviewQuestionType $type, SessionReviewAnswer $answer): ?string
    {
        return match ($type) {
            SessionReviewQuestionType::Scale => $answer->yes !== null || $answer->words !== null ? 'A question on a scale takes a rating alone.' : null,
            SessionReviewQuestionType::YesNo => $answer->rating !== null || $answer->words !== null ? 'A Yes or No question takes yes alone.' : null,
            SessionReviewQuestionType::Text => $answer->rating !== null || $answer->yes !== null ? 'A question of words takes words alone.' : null,
        };
    }
}
