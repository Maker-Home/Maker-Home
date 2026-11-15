<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Ledger\PayerSight;
use App\Services\Recovery\RecoveryReader;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the cases of failed payments a person pays for (docs/design.md PAY-22, POR-6), the newest first,
 * each with where it stands now: what the portal's banner shows while one is open. A member reads their
 * own; who else may is the permission function's (PRM-15). A caller who may not be given the person's
 * name and money is answered not found, exactly as for an id that names nobody (R129).
 */
final readonly class ListPersonRecoveryCases
{
    /**
     * @param  RecoveryReader  $reader  The cases.
     * @param  PayerSight  $sight  Whether the caller may be given the payer.
     */
    public function __construct(
        private RecoveryReader $reader,
        private PayerSight $sight,
    ) {}

    /**
     * One page of the person's cases.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<RecoveryCaseDetail>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $shown = $this->sight->forPayersList(Caller::of($request), $personId);
        if ($shown instanceof Refusal) {
            return $shown;
        }
        $page = $this->reader->casesOf($personId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(fn (RecoveryCase $case): RecoveryCaseDetail => RecoveryCaseDetail::of($this->reader->view($case)), $page->items), $page->nextCursor);
    }
}
