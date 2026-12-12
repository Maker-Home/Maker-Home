<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Http\Requests\Violations\WithdrawViolationRequest;
use App\Http\Resources\Violations\Violation;
use App\Models\Violations\Violation as ViolationRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Violations\ViolationOwnRecord;
use App\Services\Violations\ViolationResources;
use App\Services\Violations\Violations;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Withdraw a violation with a reason (docs/design.md VIO-8, VIO-6), from Withdraw on its row or in its page's
 * More: it counts for nothing from now, stays on the record as withdrawn with who, when and why, is never
 * deleted and is not undone. The person is told where its type told them. A repeat sent with the same
 * idempotency key answers the first withdrawal.
 */
final readonly class WithdrawViolation
{
    /**
     * @param  Violations  $violations  Withdraws it.
     * @param  ActedByCaller  $actors  Who withdraws it.
     * @param  ViolationResources  $resources  The answer.
     * @param  ViolationOwnRecord  $own  Whether the violation is the caller's own, or a key's maker's.
     */
    public function __construct(
        private ViolationOwnRecord $own,
        private Violations $violations,
        private ActedByCaller $actors,
        private ViolationResources $resources,
    ) {}

    /**
     * Withdraw it.
     *
     * @param  WithdrawViolationRequest  $request  The reason.
     * @param  ViolationRecord  $violationId  The violation the path names.
     * @return Violation|Refusal A refusal with code `ownRecord` for a violation of the caller's own or a key's maker's; `violationWithdrawn` for one withdrawn already.
     */
    public function __invoke(WithdrawViolationRequest $request, ViolationRecord $violationId): Violation|Refusal
    {
        $own = $this->own->refusalFor(Caller::of($request), $violationId->person_id);
        if ($own !== null) {
            return $own;
        }
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $withdrawn = $this->violations->withdraw($violationId, $request->reason(), $by);

        return $withdrawn instanceof Refusal ? $withdrawn : $this->resources->one($withdrawn);
    }
}
