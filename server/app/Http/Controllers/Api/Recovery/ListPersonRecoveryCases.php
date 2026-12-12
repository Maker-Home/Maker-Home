<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Http\Requests\Recovery\ListPersonRecoveryCasesRequest;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\People\Person;
use App\Services\Ledger\PayerVisibility;
use App\Services\Recovery\RecoveryCaseListing;
use App\Services\Recovery\RecoveryCaseResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the cases of failed payments a person pays for (docs/design.md PAY-22, POR-6), the newest first,
 * each with where it stands now: what the portal's banner shows while one is open. The list is kept to
 * standings as the list across people is, and with no standing it holds every case; the portal's banner
 * reads it kept to the open ones, `retrying,waitingOnMember,withAdmins`. A member reads their own; who
 * else may is the permission function's (PRM-15). A caller who may not be given the person's name and
 * money is refused naming the permission that shows what they may not see, exactly as for an id that names
 * nobody (R129).
 */
final readonly class ListPersonRecoveryCases
{
    /**
     * @param  RecoveryCaseListing  $listing  The cases, kept to standings.
     * @param  RecoveryCaseResources  $resources  Each as it stands.
     * @param  PayerVisibility  $visibility  Whether the caller may be given the payer.
     */
    public function __construct(
        private RecoveryCaseListing $listing,
        private RecoveryCaseResources $resources,
        private PayerVisibility $visibility,
    ) {}

    /**
     * One page of the person's cases.
     *
     * @param  ListPersonRecoveryCasesRequest  $request  The standings and the page.
     * @param  Person  $personId  The person the path named.
     * @return Page<RecoveryCaseDetail>|Refusal A refusal with code `permissionMissing` for a person the caller does
     *                                          not reach or whose money they may not be given, or `invalidArgument` for a cursor this
     *                                          list did not give.
     */
    public function __invoke(ListPersonRecoveryCasesRequest $request, Person $personId): Page|Refusal
    {
        $caller = Caller::of($request);
        $shown = $this->visibility->forPayersList($request, $personId);
        if ($shown instanceof Refusal) {
            return $shown;
        }
        $page = $this->listing->ofPayer($personId, $request->standings(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->rows($page->items, $caller));
    }
}
