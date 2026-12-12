<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Resources\InstructorPay\PersonEarning as PersonEarningResource;
use App\Models\InstructorPay\PersonEarning;
use App\Services\InstructorPay\PersonEarningResources;
use App\Services\InstructorPay\PersonEarnings;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Approve a line of what an instructor earned (docs/design.md INS-5): the treasurer's review, after which
 * it leaves the list of instructor pay. An approval of a line approved already changes nothing and answers
 * the line as it stands. The treasurer approves their own lines as anyone's. An integration key given the
 * permission approves as the treasurer does, a line that pays its maker among them, and the approval names
 * the key as who gave it (API-22). Until the migration that keeps the key has run, a key is refused as
 * unavailable.
 */
final readonly class ApprovePersonEarning
{
    /**
     * @param  PersonEarnings  $earnings  Records the approval.
     * @param  PersonEarningResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who acts: the person signed in, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the records the act writes keep the key yet.
     */
    public function __construct(
        private PersonEarnings $earnings,
        private PersonEarningResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Approve it.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  PersonEarning  $personEarningId  The line the path names.
     * @return PersonEarningResource|Refusal A refusal: `noCredential` for a caller who is neither a person on record
     *                                       nor an integration key; `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(Request $request, PersonEarning $personEarningId): PersonEarningResource|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'approve instructor pay', ['person_earning_approvals.approved_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }

        return $this->resources->one($this->earnings->approve($personEarningId, $by));
    }
}
