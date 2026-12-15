<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRepository;
use App\Http\Requests\Registrations\ReadWalkInCodeRequest;
use App\Http\Resources\Registrations\WalkInCode as WalkInCodeResource;
use App\Models\Registrations\WalkInCode;
use App\Services\Registrations\WalkInCodeResources;
use App\Services\Registrations\WalkInCodes;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Read a walk-in code (docs/design.md EVT-40): the session it lets a person into, when it runs out and
 * where it stands. The page a person opens by scanning the code reads it first.
 *
 * Anyone may read it with the code's secret, in the query: its id alone is answered as a code that does not
 * exist, and a wrong secret is written as a refused credential against the caller's address, and its
 * refusal counted once, as a failure of the class by the rate limit step. It names
 * nobody. While the code is the caller's to use, `open`, or being paid for or used by their own purchase
 * or registration, it gives the session whole, a session for members included, as the code lets them in, and
 * what its seat costs them (`price`), so their page shows what they pay before they pay it. A caller who is
 * signed in is told what the code is to them (`yours`), worked out with what it lifts, so their page says
 * what is so before they press.
 */
final readonly class ReadWalkInCode
{
    /**
     * @param  WalkInCodes  $codes  The secret's check.
     * @param  WalkInCodeResources  $resources  The answer.
     * @param  PersonRepository  $people  The caller signed in.
     */
    public function __construct(
        private WalkInCodes $codes,
        private WalkInCodeResources $resources,
        private PersonRepository $people,
    ) {}

    /**
     * Read it.
     *
     * @param  ReadWalkInCodeRequest  $request  The secret.
     * @param  WalkInCode  $walkInCodeId  The code the path names.
     * @return WalkInCodeResource|Refusal A refusal with code `notFound` for a wrong secret.
     */
    public function __invoke(ReadWalkInCodeRequest $request, WalkInCode $walkInCodeId): WalkInCodeResource|Refusal
    {
        $proven = $this->codes->proven($walkInCodeId, $request->secret(), AddressDetails::of($request)->callerAddress());

        if ($proven instanceof Refusal) {
            return $proven;
        }
        $caller = Caller::of($request);
        $signedIn = $caller->signedInPersonId();

        return $this->resources->read($walkInCodeId, $caller, $signedIn === null ? null : $this->people->find($signedIn->value), $request->pricingLevelId());
    }
}
