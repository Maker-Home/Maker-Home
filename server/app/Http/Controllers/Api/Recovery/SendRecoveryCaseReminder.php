<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Contracts\RandomSource;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\Recovery\RecoveryCase;
use App\Services\Recovery\RecoveryCaseResources;
use App\Services\Recovery\RecoveryReminders;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Send the payer a reminder about an open case of a failed payment (docs/design.md PAY-26, PAY-35): the
 * payment problem notice again, with a new link to pay what the case owes, on the channels the payer
 * chose, with no words of the admin's own. An admin presses it on the case's page or a row of the
 * payments board. The message is sent afterwards, while the case is still open and not held; the answer is
 * the case. A held case is refused, and is released first. It is refused without an `Idempotency-Key`,
 * and a repeat under one sends nothing more.
 */
final readonly class SendRecoveryCaseReminder
{
    /** How many random bytes a reminder's own id is made of. */
    private const int ID_BYTES = 16;

    /**
     * @param  RecoveryReminders  $reminders  Orders it.
     * @param  RecoveryCaseResources  $resources  The case as it stands.
     * @param  RandomSource  $random  The reminder's own id.
     */
    public function __construct(
        private RecoveryReminders $reminders,
        private RecoveryCaseResources $resources,
        private RandomSource $random,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The caller.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     * @return RecoveryCaseDetail|Refusal The case. A refusal with code `caseNotOpen` for a case recovered,
     *                                    ended or held.
     */
    public function __invoke(Request $request, RecoveryCase $recoveryCaseId): RecoveryCaseDetail|Refusal
    {
        $ordered = $this->reminders->order($recoveryCaseId, PublicId::fromBits($this->random->bytes(self::ID_BYTES))->value);
        if ($ordered instanceof Refusal) {
            return $ordered;
        }

        return $this->resources->whole($recoveryCaseId, Caller::of($request));
    }
}
