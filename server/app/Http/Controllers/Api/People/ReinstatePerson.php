<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\Suspensions;
use App\Models\People\Person;
use App\Services\People\CallingPerson;
use Illuminate\Http\Request;

/**
 * Reinstate a suspended person (docs/design.md MEM-10): every suspension that holds is lifted, and
 * standing returns to whatever the recorded facts give, since it is derived. Reinstating a person who is
 * not suspended changes nothing.
 */
final readonly class ReinstatePerson
{
    /**
     * @param  Suspensions  $suspensions  Lifts the suspension.
     * @param  CallingPerson  $callers  Who lifts it.
     */
    public function __construct(
        private Suspensions $suspensions,
        private CallingPerson $callers,
    ) {}

    /**
     * Lift it.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  Person  $personId  The person the path named.
     */
    public function __invoke(Request $request, Person $personId): null
    {
        $this->suspensions->reinstate($personId, $this->callers->of($request));

        return null;
    }
}
