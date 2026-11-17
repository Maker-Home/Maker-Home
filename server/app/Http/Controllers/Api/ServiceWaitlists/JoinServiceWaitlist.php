<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceWaitlists;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\ServiceWaitlists\JoinServiceWaitlistRequest;
use App\Http\Resources\ServiceWaitlists\ServiceWaitlistEntry;
use App\Models\People\Person;
use App\Services\Services\Services;
use App\Services\Services\ServiceWaitlistAnswers;
use App\Services\Services\ServiceWaitlists;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Join the waitlist of an extra service for a person (docs/design.md SVC-10): the portal's Services page
 * calls it when every unit of a service is taken, for the member or for the person they pay for. The person
 * is offered the next unit that frees, in order of joining, and told; until then the units the waitlist
 * asks are free to nobody else. An entry that stands for the person at the service is answered as it is,
 * so a repeat joins once. It makes no holding and no invoice.
 */
final readonly class JoinServiceWaitlist
{
    /**
     * @param  Services  $services  The service.
     * @param  ServiceWaitlists  $waitlists  Joins it.
     * @param  ServiceWaitlistAnswers  $answers  The answer.
     */
    public function __construct(
        private Services $services,
        private ServiceWaitlists $waitlists,
        private ServiceWaitlistAnswers $answers,
    ) {}

    /**
     * Join it.
     *
     * @param  JoinServiceWaitlistRequest  $request  The service.
     * @param  Person  $personId  The person who will wait.
     * @return ServiceWaitlistEntry|Refusal A refusal: `unknownReference` naming `serviceId` for a service
     *                                      that is not on file or not offered, or one only admins give;
     *                                      `serviceNotNumbered` for a service with no numbered units;
     *                                      `notInGoodStanding` for a person not in good standing;
     *                                      `serviceNotFull` while a unit is free to them.
     */
    public function __invoke(JoinServiceWaitlistRequest $request, Person $personId): ServiceWaitlistEntry|Refusal
    {
        $service = $this->services->find($request->serviceId());
        if ($service === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That service is not offered.', 'serviceId names no service.', ['serviceId' => 'No such service.']);
        }
        $joined = $this->waitlists->join($service, $personId);

        return $joined instanceof Refusal ? $joined : $this->answers->one($joined, Caller::of($request));
    }
}
