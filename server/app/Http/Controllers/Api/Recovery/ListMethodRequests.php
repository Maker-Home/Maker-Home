<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Http\Requests\Recovery\ListMethodRequestsRequest;
use App\Http\Resources\Recovery\RecoveryMethodRequest;
use App\Models\People\Person;
use App\Models\Recovery\MethodRequest;
use App\Services\Ledger\PayerSight;
use App\Services\Recovery\MethodRequestAnswers;
use App\Services\Recovery\MethodRequests;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\JobQueue\SectionPager;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * List the requests that people save a payment method while nothing is owed (docs/design.md PAY-49,
 * W-91), the newest first, of one state or one reason where asked: who is asked, why, who has saved one
 * since, and when a link was last opened and when the newest runs out. A page costs a fixed number of
 * statements. A request names its person
 * whole, so one whose person's name and money the caller may not be given is in no page and no count:
 * the list is kept to the people the caller may be given before it is paged (R129).
 */
final readonly class ListMethodRequests
{
    /**
     * @param  MethodRequests  $requests  The requests.
     * @param  MethodRequestAnswers  $answers  Each with what became of its links.
     * @param  PayerSight  $sight  Whether the caller may be given each person.
     * @param  SectionPager  $pager  Pages the list.
     */
    public function __construct(
        private MethodRequests $requests,
        private MethodRequestAnswers $answers,
        private PayerSight $sight,
        private SectionPager $pager,
    ) {}

    /**
     * One page of the requests.
     *
     * @param  ListMethodRequestsRequest  $request  The filters and the page.
     * @return Page<RecoveryMethodRequest>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListMethodRequestsRequest $request): Page|Refusal
    {
        $listed = $this->requests->listed($request->state(), $request->reason());
        $people = [];
        foreach ($listed as [, $person]) {
            $people[$person->id] = $person;
        }
        $seen = $this->sight->showsEach(Caller::of($request), array_values($people));
        $shown = array_values(array_filter($listed, static fn (array $one): bool => $seen[$one[1]->public_id] ?? false));
        $page = $this->pager->page([$shown], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $items = [];
        foreach ($page->items as $item) {
            if (is_array($item) && ($item[0] ?? null) instanceof MethodRequest && ($item[1] ?? null) instanceof Person) {
                $savedAt = $item[2] ?? null;
                $items[] = [$item[0], $item[1], $savedAt instanceof CarbonImmutable ? $savedAt : null];
            }
        }

        return new Page($this->answers->of($items), $page->nextCursor);
    }
}
