<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Http\Requests\PaymentReports\AddDisputeNoteRequest;
use App\Http\Resources\PaymentReports\PaymentReportsDispute;
use App\Models\PaymentReports\Dispute;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\PaymentReports\Disputes;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Note a dispute (docs/design.md PAY-11): what an admin sent the payment company or heard from the payer.
 * The note names its admin, or the integration key given the permission that wrote it (API-22); the
 * dispute is answered with the note. It is refused without an `Idempotency-Key`, so a second press writes
 * no second note (API-4). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class AddDisputeNote
{
    /**
     * @param  Disputes  $disputes  Writes the note and reads the dispute back.
     * @param  ActedByCaller  $actors  Who writes it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a note keeps the key yet.
     */
    public function __construct(
        private Disputes $disputes,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Note it.
     *
     * @param  AddDisputeNoteRequest  $request  The note.
     * @param  Dispute  $disputeId  The dispute the path named.
     * @return PaymentReportsDispute|Refusal A refusal: `noCredential` for a caller who is neither a person on
     *                                       file nor a key; `unavailable` for a key while the update that
     *                                       keeps it has not run.
     */
    public function __invoke(AddDisputeNoteRequest $request, Dispute $disputeId): PaymentReportsDispute|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'note disputes', ['dispute_notes.written_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $this->disputes->note($disputeId, $request->words(), $by);

        return PaymentReportsDispute::of($this->disputes->view($disputeId));
    }
}
