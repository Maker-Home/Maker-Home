<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\PaymentReports\AddDisputeNoteRequest;
use App\Http\Resources\PaymentReports\PaymentReportsDispute;
use App\Models\PaymentReports\Dispute;
use App\Services\PaymentReports\Disputes;
use App\Support\Api\Caller;

/**
 * Note a dispute (docs/design.md PAY-11): what an admin sent the payment company or heard from the payer.
 * The note names its admin, so `money.dispute.work` is asked of a person; the dispute is answered with the
 * note. It is refused without an `Idempotency-Key`, so a second press writes no second note (API-4).
 */
final readonly class AddDisputeNote
{
    /**
     * @param  Disputes  $disputes  Writes the note and reads the dispute back.
     * @param  PersonRecords  $people  The admin.
     */
    public function __construct(
        private Disputes $disputes,
        private PersonRecords $people,
    ) {}

    /**
     * Note it.
     *
     * @param  AddDisputeNoteRequest  $request  The note.
     * @param  Dispute  $disputeId  The dispute the path named.
     *
     * @throws \LogicException When the caller names no person on file, which the permission's answer for a
     *                         key never lets through.
     */
    public function __invoke(AddDisputeNoteRequest $request, Dispute $disputeId): PaymentReportsDispute
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('A dispute is noted by a person on file.');
        }
        $this->disputes->note($disputeId, $request->words(), $by);

        return PaymentReportsDispute::of($this->disputes->view($disputeId));
    }
}
