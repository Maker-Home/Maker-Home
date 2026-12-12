<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Activity;

use App\Http\Requests\Activity\ListPersonActivityRequest;
use App\Http\Resources\Activity\PersonActivity;
use App\Models\People\Person;
use App\Services\Activity\ActivityReader;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List a person's activity, one list in time order (docs/design.md ADM-2, R525, P6): every scan with its
 * answer, a message sent, an invoice, a payment, a change of standing, an agreement signed, a change to
 * the record, newest first, read from the records each part keeps and merged when asked. Nothing new is
 * stored. No relationship gives the list, so it is an admin's. Each type is shown only to a caller who
 * also holds that type's own permission for the person; a type that asks a recent reauthentication, as the scans
 * do, is held back without one and named in `waitingOnReauthentication`, and the same call shows it once the reauthentication
 * is given. A type whose part fails to answer is left out, and the others answer.
 */
final readonly class ListPersonActivity
{
    /**
     * @param  ActivityReader  $reader  Merges the types' lines.
     */
    public function __construct(private ActivityReader $reader) {}

    /**
     * One page of the person's activity.
     *
     * @param  ListPersonActivityRequest  $request  The types and the page, and the caller.
     * @param  Person  $personId  The person the path named.
     * @return PersonActivity|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListPersonActivityRequest $request, Person $personId): PersonActivity|Refusal
    {
        $page = $this->reader->page(Caller::of($request), $personId, $request->types(), $request->cursor(), $request->limit(), $request->returnTotalSize());

        return $page instanceof Refusal ? $page : PersonActivity::of($page);
    }
}
