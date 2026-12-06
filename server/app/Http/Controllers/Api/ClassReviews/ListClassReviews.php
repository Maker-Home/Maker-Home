<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassReviews;

use App\Http\Requests\ClassReviews\ListClassReviewsRequest;
use App\Http\Resources\ClassReviews\ClassReview as ClassReviewAnswer;
use App\Models\ClassReviews\ClassReview;
use App\Services\ClassReviews\ClassReviewAnswers;
use App\Services\ClassReviews\ClassReviewReader;
use App\Services\Lists\DayRanges;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List class reviews (docs/design.md EVT-47), newest asked first: the admins' list of reviews under the admin
 * screens, for whoever views every review, with who wrote each. A class, a course or an instructor named by
 * no record lists nothing.
 */
final readonly class ListClassReviews
{
    /**
     * @param  ClassReviewReader  $reader  The reviews.
     * @param  ClassReviewAnswers  $answers  The answer for each.
     * @param  DayRanges  $ranges  Resolves a preset of the moments answered.
     */
    public function __construct(
        private ClassReviewReader $reader,
        private ClassReviewAnswers $answers,
        private DayRanges $ranges,
    ) {}

    /**
     * One page of the reviews.
     *
     * @param  ListClassReviewsRequest  $request  The filters and the page.
     * @return Page<ClassReviewAnswer>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListClassReviewsRequest $request): Page|Refusal
    {
        $filter = $this->reader->filter($request->eventId(), $request->courseId(), $request->instructorId(), $request->state(), $request->quotable(), $request->answeredFrom($this->ranges), $request->answeredBefore($this->ranges));
        $page = $this->reader->page($filter, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        /** @var list<ClassReview> $items */
        $items = $page->items;

        return $page->withItems($this->answers->many($items));
    }
}
