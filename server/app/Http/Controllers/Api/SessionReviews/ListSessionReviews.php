<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionReviews;

use App\Contracts\Authorizer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\SessionReviews\ListSessionReviewsRequest;
use App\Http\Resources\SessionReviews\SessionReview as SessionReviewResource;
use App\Models\SessionReviews\SessionReview;
use App\Services\Lists\DayRanges;
use App\Services\RateLimits\AfterTransactions;
use App\Services\SessionReviews\SessionReviewReader;
use App\Services\SessionReviews\SessionReviewResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List session reviews (EVT-47), newest asked first, for whoever views every review, with who wrote each:
 * filtered by session, program, instructor, state, whether the words may be quoted, the span answered in, and
 * whether a picture waits for approval or is approved. A session, a program or an instructor named by no
 * record lists nothing.
 */
final readonly class ListSessionReviews
{
    /**
     * @param  SessionReviewReader  $reader  The reviews.
     * @param  SessionReviewResources  $resources  The answer for each.
     * @param  DayRanges  $ranges  Resolves a preset of the moments answered.
     * @param  Authorizer  $permissions  Whether the caller sees every review's pictures.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private SessionReviewReader $reader,
        private SessionReviewResources $resources,
        private DayRanges $ranges,
        private Authorizer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * One page of the reviews.
     *
     * @param  ListSessionReviewsRequest  $request  The filters and the page.
     * @return Page<SessionReviewResource>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give;
     *                                             `permissionMissing` for the filter on pictures from a caller who does
     *                                             not see every review's pictures, or `secondFactorNeeded` where only
     *                                             their roles would let them and those powers are not live.
     */
    public function __invoke(ListSessionReviewsRequest $request): Page|Refusal
    {
        $pictures = $request->pictures();
        if ($pictures !== null) {
            $sees = $this->permissions->checkAllRecords(Caller::of($request), Permission::EventsSessionReviewPictureView);
            if ($sees !== true) {
                $caller = Caller::of($request);
                $this->after->run(function () use ($caller): void {
                    $this->refusals->countPermissionRefusal($caller->logName());
                });

                return $sees;
            }
        }
        $filter = $this->reader->filter($request->sessionId(), $request->programId(), $request->instructorId(), $request->state(), $request->quotable(), $request->answeredFrom($this->ranges), $request->answeredBefore($this->ranges), $pictures);
        $page = $this->reader->page($filter, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        /** @var list<SessionReview> $items */
        $items = $page->items;

        return $page->withItems($this->resources->many($items, caller: Caller::of($request)));
    }
}
