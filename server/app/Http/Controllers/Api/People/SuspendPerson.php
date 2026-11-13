<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\Suspensions;
use App\Http\Requests\People\SuspendPersonRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\CallingPerson;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Suspend a person, at once and with a reason (docs/design.md MEM-10, SEC-21, API-15, API-18). It is
 * separate from payment. A suspended person's tokens are refused from that moment, and the
 * `membership.suspended` hook it announces is how the sign-in part ends every sign-in session and
 * personal token of theirs.
 */
final readonly class SuspendPerson
{
    /**
     * @param  Suspensions  $suspensions  Suspends.
     * @param  CallingPerson  $callers  Who suspends.
     * @param  PersonViews  $views  Reads what the answer says.
     */
    public function __construct(
        private Suspensions $suspensions,
        private CallingPerson $callers,
        private PersonViews $views,
    ) {}

    /**
     * Suspend them.
     *
     * @param  SuspendPersonRequest  $request  Why.
     * @param  PersonRecord  $personId  The person the path named.
     * @return Person|Refusal The person, suspended; a refusal only where the suspension service gives one.
     */
    public function __invoke(SuspendPersonRequest $request, PersonRecord $personId): Person|Refusal
    {
        $suspension = $this->suspensions->suspend($personId, $request->reason(), $this->callers->of($request));
        if ($suspension instanceof Refusal) {
            return $suspension;
        }

        return Person::of($this->views->of($personId, Caller::of($request)));
    }
}
