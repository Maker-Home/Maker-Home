<?php

declare(strict_types=1);

namespace App\Services\ClassReviews;

use App\Contracts\SettingsReader;
use App\Enums\ClassReviews\ClassReviewPictureStanding;
use App\Enums\ClassReviews\ClassReviewState;
use App\Models\ClassReviews\ClassReview;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\ClassReviews\ClassReviewFilter;
use App\Support\ClassReviews\ClassReviewSettings;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * The list of class reviews (docs/design.md EVT-47), newest asked first, each filter a condition of the one
 * query: a class, a course, an instructor of the class, a state worked out in the query from when each was
 * asked and answered and the days a review stays open, whether its words may be quoted, and a span of the
 * moments it was answered.
 */
final readonly class ClassReviewReader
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
     * @param  ?string  $eventId  The class's public id; null for any.
     * @param  ?string  $courseId  The course's public id; null for any.
     * @param  ?string  $instructorId  The instructor's public id; null for any.
     * @param  ?ClassReviewState  $state  The state; null for any.
     * @param  ?bool  $quotable  Whether its words may be quoted; null for either.
     * @param  ?\DateTimeImmutable  $answeredFrom  The first moment of the span answered in; null for none.
     * @param  ?\DateTimeImmutable  $answeredBefore  The moment the span ends before; null for none.
     * @param  ?ClassReviewPictureStanding  $pictures  Those with a picture waiting, or with one approved; null for any.
     */
    public function filter(?string $eventId, ?string $courseId, ?string $instructorId, ?ClassReviewState $state, ?bool $quotable, ?\DateTimeImmutable $answeredFrom, ?\DateTimeImmutable $answeredBefore, ?ClassReviewPictureStanding $pictures = null): ClassReviewFilter
    {
        return new ClassReviewFilter(
            $eventId === null ? null : (int) (Event::query()->where('public_id', $eventId)->value('id') ?? 0),
            $courseId === null ? null : (int) (Course::query()->where('public_id', $courseId)->value('id') ?? 0),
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
     * @param  ClassReviewFilter  $filter  The filters.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<ClassReview>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(ClassReviewFilter $filter, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $this->query($filter)->orderByDesc('created_at')->orderByDesc('id');

        /** @var Page<ClassReview>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * The query of the reviews the filter keeps, in no order.
     *
     * @param  ClassReviewFilter  $filter  The filters.
     * @return Builder<ClassReview>
     */
    public function query(ClassReviewFilter $filter): Builder
    {
        $query = ClassReview::query();
        if ($filter->eventKey !== null) {
            $query->where('event_id', $filter->eventKey);
        }
        if ($filter->courseKey !== null) {
            $query->where('course_id', $filter->courseKey);
        }
        if ($filter->instructorKey !== null) {
            $instructor = $filter->instructorKey;
            $query->whereExists(static function (QueryBuilder $teaching) use ($instructor): void {
                $teaching->from('event_instructors')->whereColumn('event_instructors.event_id', 'class_reviews.event_id')->where('event_instructors.person_id', $instructor);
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
            $approved = $filter->pictures === ClassReviewPictureStanding::Approved;
            $query->whereExists(static function (QueryBuilder $pictures) use ($approved): void {
                $pictures->from('class_review_pictures')->whereColumn('class_review_pictures.class_review_id', 'class_reviews.id');
                $approved ? $pictures->whereNotNull('class_review_pictures.approved_at') : $pictures->whereNull('class_review_pictures.approved_at');
            });
        }
        if ($filter->state !== null) {
            $openSince = \DateTimeImmutable::createFromInterface($this->clock->now())->modify('-'.$this->settings->integer(ClassReviewSettings::OPEN_DAYS).' days');
            match ($filter->state) {
                ClassReviewState::Answered => $query->whereNotNull('answered_at'),
                ClassReviewState::Open => $query->whereNull('answered_at')->where('created_at', '>', $openSince),
                ClassReviewState::Closed => $query->whereNull('answered_at')->where('created_at', '<=', $openSince),
            };
        }

        return $query;
    }
}
