<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Contracts\SettingsReader;
use App\Enums\SessionReviews\SessionReviewQuestionType;
use App\Http\Resources\Reference;
use App\Http\Resources\SessionReviews\SessionReviewComment;
use App\Http\Resources\SessionReviews\SessionReviewFigure;
use App\Http\Resources\SessionReviews\SessionReviewPicture as SessionReviewPictureResource;
use App\Http\Resources\SessionReviews\SessionReviewSummary;
use App\Http\Resources\SessionReviews\SessionReviewSummarySession;
use App\Models\Programs\Program;
use App\Models\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReviewPicture;
use App\Models\SessionReviews\SessionReviewQuestion;
use App\Models\Sessions\Session;
use App\Support\SessionReviews\SessionReviewSettings;

/**
 * What the reviews of a program's classes say, naming nobody (EVT-47): for each class with a
 * review asked, newest first, how many were asked and answered, and, where at least the organization's
 * fewest were answered, the figures of each question and the words written; and the figures of the program
 * over those classes alone, so a class under the fewest tells nothing of who wrote what; and each class's
 * pictures, approved or not, apart from the words. A question is known by its key, with the words it was last
 * asked in. It reads the same few statements however many reviews the program has.
 */
final readonly class SessionReviewSummaries
{
    /**
     * @param  SessionReviewResources  $resources  Each class named with its start.
     * @param  SettingsReader  $settings  The fewest answered reviews a class needs.
     * @param  SessionReviewPictures  $pictures  The pictures of the reviews.
     */
    public function __construct(
        private SessionReviewResources $resources,
        private SettingsReader $settings,
        private SessionReviewPictures $pictures,
    ) {}

    /**
     * The summary of a program's reviews.
     *
     * @param  Program  $program  The program.
     */
    public function of(Program $program): SessionReviewSummary
    {
        return $this->read($program)['summary'];
    }

    /**
     * Each session of a program with a review asked, newest first, with its counts, and its figures and words
     * where enough were answered.
     *
     * @param  Program  $program  The program.
     * @return list<SessionReviewSummarySession>
     */
    public function sessionsOf(Program $program): array
    {
        return $this->read($program)['sessions'];
    }

    /**
     * The summary of a program's reviews and each of its sessions with a review asked, read together.
     *
     * @param  Program  $program  The program.
     * @return array{summary: SessionReviewSummary, sessions: list<SessionReviewSummarySession>}
     */
    private function read(Program $program): array
    {
        $minimum = $this->settings->integer(SessionReviewSettings::INSTRUCTOR_MINIMUM);
        /** @var list<SessionReview> $reviews */
        $reviews = array_values(SessionReview::query()->where('program_id', $program->id)->orderBy('id')->get()->all());
        $bySession = [];
        foreach ($reviews as $review) {
            $bySession[$review->session_id][] = $review;
        }
        /** @var list<Session> $sessions */
        $sessions = array_values(Session::query()->whereKey(array_keys($bySession))->get()->all());
        $summaries = $this->resources->summariesOf($sessions);
        usort($sessions, static fn (Session $one, Session $other): int => [$summaries[$other->id]->startsAt, $other->id] <=> [$summaries[$one->id]->startsAt, $one->id]);
        $answeredKeys = array_map(static fn (SessionReview $review): int => $review->id, array_values(array_filter($reviews, static fn (SessionReview $review): bool => $review->answered_at !== null)));
        $questionsOf = [];
        foreach (SessionReviewQuestion::query()->whereIn('session_review_id', $answeredKeys)->orderBy('session_review_id')->orderBy('position')->get()->all() as $question) {
            $questionsOf[$question->session_review_id][] = $question;
        }
        $picturesOf = $this->pictures->of(array_map(static fn (SessionReview $review): int => $review->id, $reviews));
        $classes = [];
        $programQuestions = [];
        $programAnswered = 0;
        foreach ($sessions as $session) {
            $asked = $bySession[$session->id];
            $answered = array_values(array_filter($asked, static fn (SessionReview $review): bool => $review->answered_at !== null));
            $shown = $answered !== [] && count($answered) >= $minimum;
            $questions = [];
            foreach ($answered as $review) {
                foreach ($questionsOf[$review->id] ?? [] as $question) {
                    $questions[] = $question;
                }
            }
            if ($shown) {
                $programAnswered += count($answered);
                array_push($programQuestions, ...$questions);
            }
            $classes[] = new SessionReviewSummarySession($summaries[$session->id], count($asked), count($answered), $shown, $shown ? self::figuresOf($questions) : [], $shown ? self::commentsOf($questions) : [], $this->picturesOfClass($asked, $picturesOf));
        }

        return ['summary' => new SessionReviewSummary(Reference::of($program), $minimum, $programAnswered, self::figuresOf($programQuestions)), 'sessions' => $classes];
    }

    /**
     * The pictures of a session's reviews, approved or not, the newest first, each at the URL of its own read,
     * which names no review, so a picture tells nothing of which review it came with.
     *
     * @param  list<SessionReview>  $reviews  The session's reviews.
     * @param  array<int, list<SessionReviewPicture>>  $picturesOf  The pictures of the program's reviews, by review row key.
     * @return list<SessionReviewPictureResource>
     */
    private function picturesOfClass(array $reviews, array $picturesOf): array
    {
        $pictures = [];
        foreach ($reviews as $review) {
            array_push($pictures, ...($picturesOf[$review->id] ?? []));
        }
        usort($pictures, static fn (SessionReviewPicture $one, SessionReviewPicture $other): int => [$other->created_at, $other->id] <=> [$one->created_at, $one->id]);

        return $this->resources->picturesOf($pictures);
    }

    /**
     * What some answered questions say to each question of a scale or of Yes or No, by key, in the order the
     * questions were first met.
     *
     * @param  list<SessionReviewQuestion>  $questions  The questions of the answered reviews.
     * @return list<SessionReviewFigure>
     */
    public static function figuresOf(array $questions): array
    {
        $tallies = [];
        foreach ($questions as $question) {
            if ($question->type === SessionReviewQuestionType::Text) {
                continue;
            }
            $tally = $tallies[$question->key] ?? ['text' => $question->text, 'type' => $question->type, 'answered' => 0, 'sum' => 0];
            $tally['text'] = $question->text;
            $answer = $question->type === SessionReviewQuestionType::Scale ? $question->rating : ($question->yes === null ? null : ($question->yes ? 1 : 0));
            if ($answer !== null) {
                $tally['answered']++;
                $tally['sum'] += $answer;
            }
            $tallies[$question->key] = $tally;
        }
        $figures = [];
        foreach ($tallies as $key => $tally) {
            $figures[] = new SessionReviewFigure(
                (string) $key,
                $tally['text'],
                $tally['type'],
                $tally['answered'],
                $tally['type'] === SessionReviewQuestionType::Scale && $tally['answered'] > 0 ? round($tally['sum'] / $tally['answered'], 1) : null,
                $tally['type'] === SessionReviewQuestionType::YesNo && $tally['answered'] > 0 ? (int) round($tally['sum'] * 100 / $tally['answered']) : null,
            );
        }

        return $figures;
    }

    /**
     * The words written to each question of words, by key, in the order the questions were first met.
     *
     * @param  list<SessionReviewQuestion>  $questions  The questions of the answered reviews.
     * @return list<SessionReviewComment>
     */
    private static function commentsOf(array $questions): array
    {
        $words = [];
        $texts = [];
        foreach ($questions as $question) {
            if ($question->type !== SessionReviewQuestionType::Text) {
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
            $comments[] = new SessionReviewComment((string) $key, $texts[$key], $written);
        }

        return $comments;
    }
}
