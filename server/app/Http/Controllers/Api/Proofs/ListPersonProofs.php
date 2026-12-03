<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Proofs;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\People\Proof;
use App\Models\People\Person;
use App\Services\People\PersonProofsInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List a person's proofs for a lower price (docs/design.md MEM-23): an admin's page of a person shows them,
 * and the person's own profile, each going on from the first page that the person's read gives in its
 * include `proofs`. Ended ones are listed too, the newest first. Who recorded and ended each, and why, are
 * given only to a caller who reads people's proofs. A person the caller may not see is refused, exactly as
 * an id that names nobody is (R129).
 */
final readonly class ListPersonProofs
{
    /**
     * @param  PersonProofsInclude  $proofs  Builds the page, as the include does.
     */
    public function __construct(private PersonProofsInclude $proofs) {}

    /**
     * One page of the person's proofs.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<Proof>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        return $this->proofs->page($personId, $request->page());
    }
}
