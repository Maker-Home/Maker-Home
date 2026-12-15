<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Contracts\SettingsReader;
use App\Enums\SessionReviews\SessionReviewPictureStatus;
use App\Enums\SessionReviews\SessionReviewState;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\SessionReviews\SessionReview;
use App\Models\Sessions\Session;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\SessionReviews\SessionReviewFilter;
use App\Support\SessionReviews\SessionReviewSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * The list of session reviews (docs/design.md EVT-47), newest asked first, each filter a condition of the one
 * query: a class, a program, an instructor of the class, a state worked out in the query from when each was
 * asked and answered and the days a review stays open, whether its words may be quoted, and a span of the
 * moments it was answered.
 */
final readonly class SessionReviewReader
{
    /**
     * @param  CursorPager  $pager  Pages the list.
     * @param  SettingsReader  $settings  The days a review stays open.
     * @param  ClockInterface  $clock  The moment now.
     */
    public function __construct(
        private CursorPager $pager,
        private SettingsReader $settings,
        private ClockInterface $clock,
    ) {}

    /**
     * The filter of the ids and values a list was sent, each record by its row key: an id that names no
     * record keeps nothing.
     *
     * @param  ?string  $sessionId  The session's public id; null for any.
     * @param  ?string  $programId  The program's public id; null for any.
     * @param  ?string  $instructorId  The instructor's public id; null for any.
     * @param  ?SessionReviewState  $state  The state; null for any.
     * @param  ?bool  $quotable  Whether its words may be quoted; null for either.
     * @param  ?\DateTimeImmutable  $answeredFrom  The first moment of the span answered in; null for none.
     * @param  ?\DateTimeImmutable  $answeredBefore  The moment the span ends before; null for none.
     * @param  ?SessionReviewPictureStatus  $pictures  Those with a picture waiting, or with one approved; null for any.
     */
    public function filter(?string $sessionId, ?string $programId, ?string $instructorId, ?SessionReviewState $state, ?bool $quotable, ?\DateTimeImmutable $answeredFrom, ?\DateTimeImmutable $answeredBefore, ?SessionReviewPictureStatus $pictures = null): SessionReviewFilter
    {
        return new SessionReviewFilter(
            $sessionId === null ? null : (int) (Session::query()->where('public_id', $sessionId)->value('id') ?? 0),
            $programId === null ? null : (int) (Program::query()->where('public_id', $programId)->value('id') ?? 0),
            $instructorId === null ? null : (int) (Person::query()->where('public_id', $instructorId)->value('id') ?? 0),
            $state,
            $quotable,
            $answeredFrom,
            $answeredBefore,
            $pictures,
        );
    }

    /**
     * One page of the reviews the filter keeps.
     *
     * @param  SessionReviewFilter  $filter  The filters.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<SessionReview>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(SessionReviewFilter $filter, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $this->query($filter)->orderByDesc('created_at')->orderByDesc('id');

        /** @var Page<SessionReview>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * The query of the reviews the filter keeps, in no order.
     *
     * @param  SessionReviewFilter  $filter  The filters.
     * @return Builder<SessionReview>
     */
    public function query(SessionReviewFilter $filter): Builder
    {
        $query = SessionReview::query();
        if ($filter->sessionKey !== null) {
            $query->where('session_id', $filter->sessionKey);
        }
        if ($filter->programKey !== null) {
            $query->where('program_id', $filter->programKey);
        }
        if ($filter->instructorKey !== null) {
            $instructor = $filter->instructorKey;
            $query->whereExists(static function (QueryBuilder $teaching) use ($instructor): void {
                $teaching->from('session_instructors')->whereColumn('session_instructors.session_id', 'session_reviews.session_id')->where('session_instructors.person_id', $instructor);
            });
        }
        if ($filter->quotable !== null) {
            $filter->quotable ? $query->where('quotable', true) : $query->where(static fn (Builder $not): Builder => $not->whereNull('quotable')->orWhere('quotable', false));
        }
        if ($filter->answeredFrom !== null) {
            $query->where('answered_at', '>=', $filter->answeredFrom);
        }
        if ($filter->answeredBefore !== null) {
            $query->where('answered_at', '<', $filter->answeredBefore);
        }
        if ($filter->pictures !== null) {
            $approved = $filter->pictures === SessionReviewPictureStatus::Approved;
            $query->whereExists(static function (QueryBuilder $pictures) use ($approved): void {
                $pictures->from('session_review_pictures')->whereColumn('session_review_pictures.session_review_id', 'session_reviews.id');
                $approved ? $pictures->whereNotNull('session_review_pictures.approved_at') : $pictures->whereNull('session_review_pictures.approved_at');
            });
        }
        if ($filter->state !== null) {
            $openSince = \DateTimeImmutable::createFromInterface($this->clock->now())->modify('-'.$this->settings->integer(SessionReviewSettings::OPEN_DAYS).' days');
            match ($filter->state) {
                SessionReviewState::Answered => $query->whereNotNull('answered_at'),
                SessionReviewState::Open => $query->whereNull('answered_at')->where('created_at', '>', $openSince),
                SessionReviewState::Closed => $query->whereNull('answered_at')->where('created_at', '<=', $openSince),
            };
        }

        return $query;
    }
}
