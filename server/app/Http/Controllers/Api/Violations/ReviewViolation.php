<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Http\Requests\Violations\ReviewViolationRequest;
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
 * Record the board's review of a violation (docs/design.md VIO-5), from Review on the person page's Tally or on
 * the violation's page: the board's decision in its words, such as "warned, no further act". One review is
 * recorded on a violation, and only on one that counts. A review on a person's newest counting violation takes
 * them off the board's task list Violations to review. Suspending and ending a membership stay their own acts.
 */
final readonly class ReviewViolation
{
    /**
     * @param  Violations  $violations  Records the review.
     * @param  ActedByCaller  $actors  Who records it.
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
     * Record it.
     *
     * @param  ReviewViolationRequest  $request  The words.
     * @param  ViolationRecord  $violationId  The violation the path names.
     * @return Violation|Refusal A refusal with code `ownRecord` for a violation of the caller's own or a key's maker's; `violationWithdrawn`, `alreadyReviewed` or `violationNotCounting`.
     */
    public function __invoke(ReviewViolationRequest $request, ViolationRecord $violationId): Violation|Refusal
    {
        $own = $this->own->refusalFor(Caller::of($request), $violationId->person_id);
        if ($own !== null) {
            return $own;
        }
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $reviewed = $this->violations->review($violationId, $request->words(), $by);

        return $reviewed instanceof Refusal ? $reviewed : $this->resources->one($reviewed);
    }
}
