<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Contracts\RandomSource;
use App\Http\Resources\Recovery\RecoveryMethodRequest;
use App\Models\Recovery\MethodRequest;
use App\Services\Recovery\MethodRequestAnswers;
use App\Services\Recovery\MethodRequests;
use App\Services\Recovery\MethodSavedNotices;
use App\Support\PublicId;

/**
 * Send a request to save a payment method again (docs/design.md PAY-49): an admin presses it from the
 * list of requests, for a person who has not saved one, so they get the message once more, with a new
 * link, as when the link they had ran out. The message is sent afterwards; the answer is the request. A
 * request whose person has saved a method, or that no longer asks, is answered as it stands, and nothing
 * is sent. It is refused without an `Idempotency-Key`, and a repeat under one sends nothing more.
 */
final readonly class SendMethodRequestReminder
{
    /** How many random bytes a reminder's own id is made of. */
    private const int ID_BYTES = 16;

    /**
     * @param  MethodRequests  $requests  Whether the request still asks.
     * @param  MethodSavedNotices  $notices  Pushes the message.
     * @param  MethodRequestAnswers  $answers  The request's answer.
     * @param  RandomSource  $random  The reminder's own id.
     */
    public function __construct(
        private MethodRequests $requests,
        private MethodSavedNotices $notices,
        private MethodRequestAnswers $answers,
        private RandomSource $random,
    ) {}

    /**
     * Send it again.
     *
     * @param  MethodRequest  $methodRequestId  The request the path named.
     */
    public function __invoke(MethodRequest $methodRequestId): RecoveryMethodRequest
    {
        if ($this->requests->stillAsks($methodRequestId)) {
            $this->notices->remind($methodRequestId, PublicId::fromBits($this->random->bytes(self::ID_BYTES))->value);
        }

        return $this->answers->of([[$methodRequestId, $this->requests->personOf($methodRequestId), $this->requests->savedAt($methodRequestId)]])[0];
    }
}
