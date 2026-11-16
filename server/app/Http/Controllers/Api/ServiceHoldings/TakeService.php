<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceHoldings;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\ServiceHoldings\TakeServiceRequest;
use App\Http\Resources\ServiceHoldings\ServiceHoldingTaken;
use App\Models\People\Person;
use App\Services\Services\ServiceHoldingAnswers;
use App\Services\Services\ServiceHoldings;
use App\Services\Services\Services;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Services\ServiceTake;

/**
 * Take an extra service for a person (docs/design.md SVC-2, SVC-3, PAY-33): a member in good standing
 * takes it for themselves, or the person who pays for them does. Where the service has numbered units the
 * first free one is held for them at once. The days up to the day before the next billing day are charged
 * to the saved method of the person who pays for the holder, so the holding then renews with whatever
 * else is due that day; the answer is the holding and the charge, not yet settled, which the client reads
 * until it is. Should the charge fail or be dropped, the take is undone and the unit is free again. A take
 * priced at nothing orders no charge.
 *
 * Only the payer's own method is charged, by the payer: anyone else orders the charge only where they hold
 * the permission to charge every record, as an admin's role gives it, with a recent reauthentication, and the charge
 * is recorded under them; so a member of a household who does not pay for it takes nothing that costs
 * money by themselves (PRM-14, D197). Two people taking the last unit at once: one holds it and the other
 * is answered that none is free. A service only admins give is not taken this way. It is refused without an
 * `Idempotency-Key` (API-4).
 */
final readonly class TakeService
{
    /** The operation's id, for the reauthentication it asks of an admin. */
    private const string OPERATION_ID = 'takeService';

    /**
     * @param  Services  $services  The term.
     * @param  ServiceHoldings  $holdings  Takes it.
     * @param  ServiceHoldingAnswers  $answers  The answer.
     * @param  PersonRecords  $people  The caller.
     * @param  PermissionAnswer  $permissions  Whether a caller who does not pay holds the permission to charge every record.
     * @param  ReauthenticationVerifier  $reauthentications  Whether such a caller gave a recent reauthentication.
     */
    public function __construct(
        private Services $services,
        private ServiceHoldings $holdings,
        private ServiceHoldingAnswers $answers,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
        private ReauthenticationVerifier $reauthentications,
    ) {}

    /**
     * Take it.
     *
     * @param  TakeServiceRequest  $request  The term.
     * @param  Person  $personId  The person who will hold it.
     * @return ServiceHoldingTaken|Refusal A refusal: `unknownReference` naming `serviceTermId` for a term or
     *                                     a service not offered, or one only admins give;
     *                                     `notInGoodStanding` for a person not in good standing;
     *                                     `noUnitFree` where every unit is taken; `permissionMissing` for a
     *                                     caller who does not pay for the holder and may not charge every
     *                                     record; `reauthenticationNeeded` for such an admin without a recent
     *                                     reauthentication; what the price quote, the ledger and the charger refuse,
     *                                     `noSavedMethod` among them.
     */
    public function __invoke(TakeServiceRequest $request, Person $personId): ServiceHoldingTaken|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $found = $this->services->findTerm($request->serviceTermId());
        if ($found === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That service is not offered on that term.', 'serviceTermId names no term.', ['serviceTermId' => 'No such term.']);
        }
        $price = $this->holdings->price($personId, $found[0], false);
        if ($price instanceof Refusal) {
            return $price;
        }
        if ($price->charges() && $price->payer->id !== $by->id) {
            $everyRecord = $this->permissions->holdsForEveryRecord($caller, Permission::MoneyInvoicePay);
            if ($everyRecord !== true) {
                return $everyRecord;
            }
            if (! $this->reauthentications->hasReauthentication($caller, Reauthentication::Recent, self::OPERATION_ID, [$personId->public_id])) {
                return StandardRefusals::reauthenticationNeeded();
            }
        }
        $taken = $this->holdings->take(new ServiceTake($personId, $found[0], $by));

        return $taken instanceof Refusal ? $taken : $this->answers->taken($taken);
    }
}
