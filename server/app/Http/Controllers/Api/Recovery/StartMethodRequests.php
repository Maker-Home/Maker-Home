<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Recovery\StartMethodRequestsRequest;
use App\Http\Resources\Recovery\RecoveryMethodRequestBatch;
use App\Models\Recovery\MethodRequest;
use App\Services\Ledger\PayerSight;
use App\Services\Recovery\MethodRequestAnswers;
use App\Services\Recovery\MethodRequests;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Ask people to save a payment method while nothing is owed (docs/design.md PAY-49, MIG-5, PAY-59,
 * decision 35): where the payment company they pay through is being left, where a card could not be taken
 * over, or where a legacy subscriber is invited to move. Each person is sent the same widening sequence a
 * failed payment has, and each message leads to the portal's payment page, where they sign in: no
 * message carries a link that saves a method (R178). A person asked already for the same reason, whose
 * request still waits, is not asked again. The messages go afterwards, so it answers before they are
 * sent. It takes an `Idempotency-Key`, so a second press asks nobody twice (API-4).
 *
 * A person not on file, one merged into another, and one whose name or money the caller may not be given
 * are each `unknownReference`, in the same words and before anything is written, so the answer tells
 * nobody whether an id is a person's (R129, SEC-10).
 */
final readonly class StartMethodRequests
{
    /**
     * @param  MethodRequests  $requests  Makes the requests.
     * @param  PersonRecords  $people  The people asked, and the admin.
     * @param  PayerSight  $sight  Whether the caller may be given each person.
     * @param  MethodRequestAnswers  $answers  Each request's answer.
     */
    public function __construct(
        private MethodRequests $requests,
        private PersonRecords $people,
        private PayerSight $sight,
        private MethodRequestAnswers $answers,
    ) {}

    /**
     * Ask them.
     *
     * @param  StartMethodRequestsRequest  $request  Why, and who.
     * @return RecoveryMethodRequestBatch|Refusal A refusal with code `unknownReference` for a person not on
     *                                            file or one the caller may not be given.
     */
    public function __invoke(StartMethodRequestsRequest $request): RecoveryMethodRequestBatch|Refusal
    {
        $caller = Caller::of($request);
        $people = [];
        foreach ($request->personIds() as $place => $personId) {
            $person = $this->people->find($personId);
            if ($person === null || $person->merged_into_person_id !== null || ! $this->sight->shows($caller, $person->publicId())) {
                return new Refusal(RefusalCode::UnknownReference, 'That person is not on file.', 'A personId names no person.', ["personIds.{$place}" => 'No such person.']);
            }
            $people[] = $person;
        }
        $admin = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        $made = $this->requests->start($people, $request->reason(), $admin);

        return new RecoveryMethodRequestBatch($this->answers->of(array_map(fn (MethodRequest $one): array => [$one, $this->requests->personOf($one), $this->requests->savedAt($one)], $made)));
    }
}
