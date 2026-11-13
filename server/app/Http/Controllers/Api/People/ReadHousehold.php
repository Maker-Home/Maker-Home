<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\Households;
use App\Http\Resources\People\Household;
use App\Models\People\Household as HouseholdRecord;
use App\Services\People\CallingPerson;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read one household (docs/design.md MEM-2, PRM-15, D142): the payer and the people paid for together.
 * Any adult on the household's account reads it, and an admin who may see every account; who reaches it
 * is the permission function's. The answer is the account of the caller where they are one of its
 * people, and the payer's otherwise. A caller who may not name the payer, such as a young person of the
 * household, is answered as not found, exactly as for one who reaches no account of it.
 */
final readonly class ReadHousehold
{
    /**
     * @param  Households  $households  The household's people.
     * @param  CallingPerson  $callers  The caller's person, where there is one.
     * @param  PersonViews  $views  Whose names the caller may see.
     */
    public function __construct(
        private Households $households,
        private CallingPerson $callers,
        private PersonViews $views,
    ) {}

    /**
     * The household.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  HouseholdRecord  $householdId  The household the path named.
     * @return Household|Refusal A refusal with code `notFound` for a caller who may not name the payer.
     */
    public function __invoke(Request $request, HouseholdRecord $householdId): Household|Refusal
    {
        $caller = Caller::of($request);
        $payer = $this->households->payer($householdId);
        if (! $this->views->mayName($payer, $caller)) {
            return StandardRefusals::notFound();
        }
        $people = $this->households->people($householdId);
        $callerPerson = $this->callers->find($request);
        $seenThrough = $payer;
        foreach ($people as $person) {
            if ($callerPerson !== null && $person->id === $callerPerson->id) {
                $seenThrough = $person;
            }
        }

        return Household::of($householdId->publicId(), $payer, $this->views->nameable($people, $caller), $seenThrough);
    }
}
