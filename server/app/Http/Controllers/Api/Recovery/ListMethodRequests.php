<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Recovery\RecoveryMethodRequest;
use App\Models\Recovery\MethodRequest;
use App\Services\Ledger\PayerSight;
use App\Services\Recovery\MethodRequests;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\JobQueue\SectionPager;
use App\Support\Refusal;

/**
 * List the requests that people save a payment method while nothing is owed (docs/design.md PAY-49,
 * W-91), the newest first: who is asked, why, and who has saved one since. A request names its person
 * whole, so one whose person's name and money the caller may not be given is in no page and no count:
 * the list is kept to the people the caller may be given before it is paged (R129).
 */
final readonly class ListMethodRequests
{
    /**
     * @param  MethodRequests  $requests  The requests.
     * @param  PayerSight  $sight  Whether the caller may be given each person.
     * @param  SectionPager  $pager  Pages the list.
     */
    public function __construct(
        private MethodRequests $requests,
        private PayerSight $sight,
        private SectionPager $pager,
    ) {}

    /**
     * One page of the requests.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<RecoveryMethodRequest>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $shown = [];
        foreach ($this->requests->all() as $methodRequest) {
            $person = $this->requests->personOf($methodRequest);
            if ($this->sight->shows($caller, $person->publicId())) {
                $shown[] = [$methodRequest, $person];
            }
        }
        $page = $this->pager->page([$shown], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $items = [];
        foreach ($page->items as $item) {
            if (is_array($item) && ($item[0] ?? null) instanceof MethodRequest) {
                $items[] = RecoveryMethodRequest::of($item[0], $item[1], $this->requests->savedAt($item[0]));
            }
        }

        return new Page($items, $page->nextCursor);
    }
}
