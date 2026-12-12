<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassReviews;

use App\Contracts\Authorizer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\ClassReviews\ListClassReviewsRequest;
use App\Http\Resources\ClassReviews\ClassReview as ClassReviewResource;
use App\Models\ClassReviews\ClassReview;
use App\Services\ClassReviews\ClassReviewReader;
use App\Services\ClassReviews\ClassReviewResources;
use App\Services\Lists\DayRanges;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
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
     * @param  ClassReviewResources  $resources  The answer for each.
     * @param  DayRanges  $ranges  Resolves a preset of the moments answered.
     * @param  Authorizer  $permissions  Whether the caller sees every review's pictures.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private ClassReviewReader $reader,
        private ClassReviewResources $resources,
        private DayRanges $ranges,
        private Authorizer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * One page of the reviews.
     *
     * @param  ListClassReviewsRequest  $request  The filters and the page.
     * @return Page<ClassReviewResource>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give;
     *                                           `permissionMissing` for the filter on pictures from a caller who does
     *                                           not see every review's pictures, or `secondFactorNeeded` where only
     *                                           their roles would let them and those powers are not live.
     */
    public function __invoke(ListClassReviewsRequest $request): Page|Refusal
    {
        $pictures = $request->pictures();
        if ($pictures !== null) {
            $sees = $this->permissions->checkAllRecords(Caller::of($request), Permission::EventsClassReviewPictureView);
            if ($sees !== true) {
                $caller = Caller::of($request);
                $this->after->run(function () use ($caller): void {
                    $this->refusals->countPermissionRefusal($caller->logName());
                });

                return $sees;
            }
        }
        $filter = $this->reader->filter($request->eventId(), $request->courseId(), $request->instructorId(), $request->state(), $request->quotable(), $request->answeredFrom($this->ranges), $request->answeredBefore($this->ranges), $pictures);
        $page = $this->reader->page($filter, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        /** @var list<ClassReview> $items */
        $items = $page->items;

        return $page->withItems($this->resources->many($items));
    }
}
