<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MembershipRenewals;

use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Services\Billing\RenewalResumptions;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Let a membership renew again whose last term was refunded whole or voided whole (docs/design.md PAY-6,
 * PAY-10, R567): an admin's page calls it from a membership whose renewal is held for that reason, once
 * the admin has decided the member goes on. From then on the billing schedule invoices the term at its
 * next run. A membership not held for a term given back is answered as it stands, and nothing is written,
 * so the same press made twice is one resumption. The answer is the membership as its read gives it. An
 * integration key given the permission resumes one too, and the resumption names the key (API-22); until
 * the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class ResumeRenewal
{
    /**
     * @param  RenewalResumptions  $resumptions  Writes the resumption.
     * @param  MembershipService  $memberships  Reads the membership back for the answer.
     * @param  ActedByCaller  $actors  Who resumes it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a resumption keeps the key yet.
     */
    public function __construct(
        private RenewalResumptions $resumptions,
        private MembershipService $memberships,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Resume it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @return Membership|Refusal A refusal: `noCredential` for a caller who is neither a person on file nor
     *                            a key; `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(Request $request, MembershipRecord $membershipId): Membership|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'resume renewals', ['renewal_resumptions.resumed_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $this->resumptions->resume($membershipId, $by);

        return Membership::of($this->memberships->views([$membershipId])[0]);
    }
}
