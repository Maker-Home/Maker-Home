<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Http\Requests\PaymentReports\AddDisputeNoteRequest;
use App\Http\Resources\PaymentReports\PaymentReportsDisputeNote;
use App\Models\PaymentReports\Dispute;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\PaymentReports\Disputes;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Note a dispute (PAY-11): what an admin sent the payment company or heard from the payer.
 * The note names its admin, or the integration key given the permission that wrote it (API-22), and is
 * answered as the dispute's list of notes gives it. It is refused without an `Idempotency-Key`, so a second press writes
 * no second note (API-4). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class AddDisputeNote
{
    /**
     * @param  Disputes  $disputes  Writes the note and reads the dispute back.
     * @param  ActedByCaller  $actors  Who writes it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a note keeps the key yet.
     * @param  IntegrationKeyService  $integrationKeys  The integration key that wrote it, as the answer names it.
     */
    public function __construct(
        private Disputes $disputes,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private IntegrationKeyService $integrationKeys,
    ) {}

    /**
     * Note it.
     *
     * @param  AddDisputeNoteRequest  $request  The note.
     * @param  Dispute  $disputeId  The dispute the path named.
     * @return PaymentReportsDisputeNote|Refusal The note. A refusal: `noCredential` for a caller who is neither a person on
     *                                           file nor a key; `unavailable` for a key while the update that
     *                                           keeps it has not run.
     */
    public function __invoke(AddDisputeNoteRequest $request, Dispute $disputeId): PaymentReportsDisputeNote|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'note disputes', ['dispute_notes.written_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $note = $this->disputes->note($disputeId, $request->words(), $by);

        return new PaymentReportsDisputeNote($this->disputes->payerIdOf($disputeId), $note->publicId(), $note->words, $note->created_at, $by->person?->publicId(), $this->integrationKeys->referenceOf($note->written_by_integration_key_id));
    }
}
