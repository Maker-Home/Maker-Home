<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Http\Resources\Reference;
use App\Http\Resources\SessionRequests\SessionSummary;
use App\Http\Resources\SessionReviews\ProgramReviewPicture;
use App\Http\Resources\SessionReviews\SessionReview as SessionReviewResource;
use App\Http\Resources\SessionReviews\SessionReviewPicture as SessionReviewPictureResource;
use App\Http\Resources\SessionReviews\SessionReviewQuestion as SessionReviewQuestionResource;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReviewPicture;
use App\Models\SessionReviews\SessionReviewQuestion;
use App\Models\Sessions\Session;
use App\Services\Permissions\PeopleMemo;
use App\Services\Sessions\SessionRepository;
use App\Support\Api\Caller;
use App\Support\Files\PictureUrls;

/**
 * The answers of session reviews (EVT-47): each with its person, its class and program, its state worked out
 * now, its pictures, and, for the read, its questions with their answers, in a fixed number of statements
 * however many reviews a page holds.
 */
final readonly class SessionReviewResources
{
    /**
     * @param  SessionReviewStatus  $status  Where a review stands and when it closes.
     * @param  SessionRepository  $sessions  Each session's title.
     * @param  SessionReviewPictures  $pictures  Each review's pictures.
     * @param  PictureUrls  $addresses  The URL of each picture.
     * @param  PeopleMemo  $peopleKept  Keeps each review's person for the caller of a page, whom the permission function asks of each review.
     */
    public function __construct(
        private SessionReviewStatus $status,
        private SessionRepository $sessions,
        private SessionReviewPictures $pictures,
        private PictureUrls $addresses,
        private PeopleMemo $peopleKept,
    ) {}

    /**
     * The answer for one review, with its questions, as its read gives it.
     *
     * @param  SessionReview  $review  The review.
     */
    public function of(SessionReview $review): SessionReviewResource
    {
        return $this->many([$review], true)[0];
    }

    /**
     * The answers for some reviews, in their order.
     *
     * @param  list<SessionReview>  $reviews  The reviews.
     * @param  bool  $withQuestions  Whether each carries its questions, as the read gives them; a list's rows do not.
     * @param  ?Caller  $caller  The caller of a page, for whom each review's person is kept as read, so the question of each
     *                           review's pictures asks nothing more of it; null to keep nothing.
     * @return list<SessionReviewResource>
     */
    public function many(array $reviews, bool $withQuestions = false, ?Caller $caller = null): array
    {
        if ($reviews === []) {
            return [];
        }
        /** @var array<int, Registration> $registrations */
        $registrations = Registration::query()->whereKey(array_map(static fn (SessionReview $review): int => $review->registration_id, $reviews))->get()->keyBy('id')->all();
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))))->get()->keyBy('id')->all();
        foreach ($reviews as $review) {
            if (isset($registrations[$review->registration_id])) {
                $review->setRelation('registration', $registrations[$review->registration_id]);
            }
        }
        if ($caller !== null) {
            $this->peopleKept->keep($caller, array_values($people));
        }
        /** @var array<int, Session> $sessions */
        $sessions = Session::query()->whereKey(array_values(array_unique(array_map(static fn (SessionReview $review): int => $review->session_id, $reviews))))->get()->keyBy('id')->all();
        /** @var array<int, Program> $programs */
        $programs = Program::query()->whereKey(array_values(array_unique(array_map(static fn (SessionReview $review): int => $review->program_id, $reviews))))->get()->keyBy('id')->all();
        $summaries = $this->summariesOf(array_values($sessions));
        $questions = [];
        if ($withQuestions) {
            foreach (SessionReviewQuestion::query()->whereIn('session_review_id', array_map(static fn (SessionReview $review): int => $review->id, $reviews))->orderBy('position')->get()->all() as $question) {
                $questions[$question->session_review_id][] = new SessionReviewQuestionResource($question->key, $question->text, $question->type, $question->rating, $question->yes, $question->words);
            }
        }

        $pictures = $this->pictures->of(array_map(static fn (SessionReview $review): int => $review->id, $reviews));

        return array_map(function (SessionReview $review) use ($registrations, $people, $programs, $summaries, $questions, $withQuestions, $pictures): SessionReviewResource {
            $person = $people[$registrations[$review->registration_id]->person_id ?? 0] ?? null;

            return new SessionReviewResource(
                $review->publicId(),
                $person === null ? null : Reference::of($person),
                $summaries[$review->session_id],
                Reference::of($programs[$review->program_id]),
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
     * @param  list<SessionReviewPicture>  $pictures  The pictures, in the order to give them.
     * @return list<SessionReviewPictureResource>
     */
    public function picturesOf(array $pictures): array
    {
        return array_map(fn (SessionReviewPicture $picture): SessionReviewPictureResource => $this->pictureOf($picture), $pictures);
    }

    /**
     * One picture as the answers give it, at the URL of its own read.
     *
     * @param  SessionReviewPicture  $picture  The picture.
     */
    public function pictureOf(SessionReviewPicture $picture): SessionReviewPictureResource
    {
        return SessionReviewPictureResource::of($picture, $this->addresses->ofSessionReviewPicture($picture->publicId()));
    }

    /**
     * The approved pictures of the reviews of programs' classes, as a program's answer gives them: for each program
     * the newest first, at most {@see SessionReviewPictures::MOST_ON_PROGRAM}, each at the URL of its public read
     * under the program, with the class it was taken at, read in a fixed number of statements however many
     * programs are asked.
     *
     * @param  list<Program>  $programs  The programs.
     * @return array<int, list<ProgramReviewPicture>> By program row key; a program with none is left out.
     */
    public function ofPrograms(array $programs): array
    {
        $approved = $this->pictures->approvedOfPrograms(array_map(static fn (Program $program): int => $program->id, $programs));
        if ($approved === []) {
            return [];
        }
        $sessionKeys = [];
        foreach ($approved as $pairs) {
            foreach ($pairs as $pair) {
                $sessionKeys[$pair[1]] = true;
            }
        }
        /** @var list<Session> $sessions */
        $sessions = array_values(Session::query()->whereKey(array_keys($sessionKeys))->get()->all());
        $summaries = $this->summariesOf($sessions);
        $found = [];
        foreach ($programs as $program) {
            foreach ($approved[$program->id] ?? [] as [$picture, $sessionKey]) {
                if (isset($summaries[$sessionKey])) {
                    $found[$program->id][] = new ProgramReviewPicture($picture->publicId(), $this->addresses->ofProgramReviewPicture($program->publicId(), $picture->publicId()), $picture->width, $picture->height, $summaries[$sessionKey]);
                }
            }
        }

        return $found;
    }

    /**
     * Each class named with its title and its start.
     *
     * @param  list<Session>  $sessions  The classes.
     * @return array<int, SessionSummary> By the sessions' row keys.
     */
    public function summariesOf(array $sessions): array
    {
        $rules = $this->sessions->rulesOfEach($sessions);
        $summaries = [];
        foreach ($sessions as $session) {
            $summaries[$session->id] = new SessionSummary($session->publicId(), $rules[$session->id]->title, $session->starts_at);
        }

        return $summaries;
    }
}
