<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\People\Person;
use App\Services\Ledger\PayerSight;
use App\Services\Recovery\RecoveryCaseAnswers;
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
     * @param  RecoveryCaseAnswers  $answers  Each as it stands.
     * @param  PayerSight  $sight  Whether the caller may be given the payer.
     */
    public function __construct(
        private RecoveryReader $reader,
        private RecoveryCaseAnswers $answers,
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
        $caller = Caller::of($request);
        $shown = $this->sight->forPayersList($caller, $personId);
        if ($shown instanceof Refusal) {
            return $shown;
        }
        $page = $this->reader->casesOf($personId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page($this->answers->rows($page->items, $caller), $page->nextCursor);
    }
}
