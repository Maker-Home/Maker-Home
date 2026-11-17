<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\LegacySubscriptions;

use App\Http\Requests\LegacySubscriptions\EndLegacySubscriptionRequest;
use App\Http\Resources\LegacySubscriptions\LegacySubscription as LegacySubscriptionAnswer;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Services\LegacySubscriptions\LegacySubscriptionAnswers;
use App\Services\LegacySubscriptions\LegacySubscriptionChanges;
use App\Support\Refusal;

/**
 * Record that a subscription a payment company runs itself ended there, where no report of the company
 * said so (docs/design.md PAY-56, PAY-59): the subscription's page records it once the admin has seen the
 * end at the company. It does what the company's own report of an end does: it is marked ended, its hold on
 * the membership's renewal lifts, and the membership is billed here from its next term with the payer's
 * saved method, or the payer is asked to save one. The day and the admin's note are kept. While the import
 * source bills the membership, only a shadow row says it would have ended. One ended already is answered as
 * it is. No admin moves a member to a saved method by it: the end is the company's (R184).
 */
final readonly class EndLegacySubscription
{
    /**
     * @param  LegacySubscriptionChanges  $changes  Records the end.
     * @param  LegacySubscriptionAnswers  $answers  It as it stands.
     */
    public function __construct(
        private LegacySubscriptionChanges $changes,
        private LegacySubscriptionAnswers $answers,
    ) {}

    /**
     * Record it.
     *
     * @param  EndLegacySubscriptionRequest  $request  The day and the note.
     * @param  LegacySubscription  $legacySubscriptionId  The subscription the path named.
     * @return LegacySubscriptionAnswer|Refusal A refusal with code `paidAfterEnd` where a payment the company
     *                                          took after that day is on record; `unavailable` while a
     *                                          report of it is being taken.
     */
    public function __invoke(EndLegacySubscriptionRequest $request, LegacySubscription $legacySubscriptionId): LegacySubscriptionAnswer|Refusal
    {
        $ended = $this->changes->end($legacySubscriptionId, $request->endedOn(), $request->note());

        return $ended instanceof Refusal ? $ended : $this->answers->of($ended);
    }
}
