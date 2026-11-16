<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Billing;

use App\Contracts\People\PersonRecords;
use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Services\Billing\RenewalResumptions;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Let a membership renew again whose last term was refunded whole or voided whole (docs/design.md PAY-6,
 * PAY-10, R567): an admin's page calls it from a membership whose renewal is held for that reason, once
 * the admin has decided the member goes on. From then on the billing schedule invoices the term at its
 * next run. A membership not held for a term given back is answered as it stands, and nothing is written,
 * so the same press made twice is one resumption. The answer is the membership as its read gives it.
 */
final readonly class ResumeRenewal
{
    /**
     * @param  RenewalResumptions  $resumptions  Writes the resumption.
     * @param  MembershipService  $memberships  Reads the membership back for the answer.
     * @param  PersonRecords  $people  The admin.
     */
    public function __construct(
        private RenewalResumptions $resumptions,
        private MembershipService $memberships,
        private PersonRecords $people,
    ) {}

    /**
     * Resume it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     *
     * @throws \LogicException For a caller who is not a person, whom the reauthentication asked already refused.
     */
    public function __invoke(Request $request, MembershipRecord $membershipId): Membership
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('A renewal is resumed by a person, who confirmed it is them.');
        }
        $this->resumptions->resume($membershipId, $by);

        return Membership::of($this->memberships->views([$membershipId])[0]);
    }
}
