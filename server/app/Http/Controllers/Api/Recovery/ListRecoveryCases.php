<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\Recovery\ListRecoveryCasesRequest;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Services\Ledger\PayerListVisibility;
use App\Services\Lists\DayRanges;
use App\Services\Recovery\RecoveryCaseListing;
use App\Services\Recovery\RecoveryCaseResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the cases of failed payments across people (docs/design.md PAY-35, ADM-12, PAY-26): the payments
 * board, everyone who is behind on anything, membership or service, the oldest first. Each row says who,
 * what is affected, what is owed, the day it was due, where the case stands, and for the admins what comes
 * next, when its link was last opened, the last message and the last contact, and whether it is held; its
 * lines and charges are given by the case's read alone. The list is kept to standings, types, a range of
 * days the cases were due, whether a contact was logged and whether a hold is in force; with no standing
 * it holds every case. A page costs a fixed number of statements, but for whether what an open case is
 * for has ended, which the one decider of an ended term answers of each.
 *
 * Every case is its payer's money, so the list is refused to a caller who may not see the money of everyone,
 * and a filter by contact to one who may not see what admins record of everyone, naming the permission that would show the first it lacks (R129),
 * and the refusal is counted as a security event once the operation's transaction has ended (SEC-10,
 * SEC-28, API-5): the one answer a case's place in the list asks too ({@see PayerListVisibility}).
 */
final readonly class ListRecoveryCases
{
    /**
     * @param  RecoveryCaseListing  $listing  The cases kept to the filter.
     * @param  RecoveryCaseResources  $resources  Each as it stands.
     * @param  PayerListVisibility  $visibility  Whether the caller may be given every payer's cases.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(
        private RecoveryCaseListing $listing,
        private RecoveryCaseResources $resources,
        private PayerListVisibility $visibility,
        private DayRanges $ranges,
    ) {}

    /**
     * One page of the cases.
     *
     * @param  ListRecoveryCasesRequest  $request  The filters and the page.
     * @return Page<RecoveryCaseDetail>|Refusal A refusal with code `permissionMissing` for a caller who may
     *                                          not see the money of every payer, or what a filter sent reads,
     *                                          `secondFactorNeeded` where only their roles would let them and
     *                                          those powers are not live, or `invalidArgument` for a cursor this
     *                                          list did not give.
     */
    public function __invoke(ListRecoveryCasesRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $refused = $this->visibility->refusal($caller, $request->query->has('contacted') ? [VisibilityClass::Admin] : []);
        if ($refused !== null) {
            return $refused;
        }
        $page = $this->listing->page($request->filter($this->ranges), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->rows($page->items, $caller));
    }
}
