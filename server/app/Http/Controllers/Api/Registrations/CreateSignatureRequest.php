<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Registrations\CreateSignatureRequestRequest;
use App\Http\Resources\Registrations\SignatureRequest as SignatureRequestAnswer;
use App\Models\Registrations\EventCheckIn;
use App\Services\Registrations\SignatureRequestAnswers;
use App\Services\Registrations\SignatureRequests;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Show code to sign: make a signature request for a person who waits on the waiver at a class's check-in
 * (docs/design.md AGR-6), a code the person scans with their own phone to sign the waiver there. The
 * answer carries the code's secret, this once. A new code for the same person ends the one before it.
 */
final readonly class CreateSignatureRequest
{
    /**
     * @param  SignatureRequests  $requests  Makes the request.
     * @param  SignatureRequestAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who presses.
     */
    public function __construct(
        private SignatureRequests $requests,
        private SignatureRequestAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateSignatureRequestRequest  $request  How it reaches the person: a code.
     * @param  EventCheckIn  $eventCheckInId  The check-in the path names, which waits on the waiver.
     * @return SignatureRequestAnswer|Refusal A refusal: `notWaiting` for a person checked in, or an event
     *                                        that asks no waiver; `eventCanceled`; `attendanceSubmitted`;
     *                                        `agreementNeeded` for a waiver not set up.
     */
    public function __invoke(CreateSignatureRequestRequest $request, EventCheckIn $eventCheckInId): SignatureRequestAnswer|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::notFound();
        }
        $made = $this->requests->makeCode($eventCheckInId, $by);

        return $made instanceof Refusal ? $made : $this->answers->one($made->request, $made->secret);
    }
}
