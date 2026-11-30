<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Recovery\AddRecoveryCaseNoteRequest;
use App\Http\Resources\Recovery\RecoveryCaseNote;
use App\Models\Recovery\RecoveryCase;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Recovery\RecoveryCaseNotes;
use App\Services\Recovery\RecoveryReader;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Write a note on a case of a failed payment, or log a personal contact with the payer (docs/design.md
 * PAY-26): an admin presses it on the case's page or a row of the payments board. A note that records a
 * contact is the case's last contact, so the case leaves the queue of payments to recover and its next
 * step moves on. A note may be written on a case at any time, open or over. The admin who writes it is
 * named on it, or the integration key given the permission that writes it (API-22). A repeat under the
 * same `Idempotency-Key` writes nothing more. Until the migration that keeps the key has run, a key is
 * refused as unavailable.
 */
final readonly class AddRecoveryCaseNote
{
    /**
     * @param  RecoveryCaseNotes  $notes  Writes it.
     * @param  RecoveryReader  $reader  The case's payer.
     * @param  ActedByCaller  $actors  Who writes it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a note keeps the key yet.
     * @param  IntegrationKeyService  $integrationKeys  The key, as the answer gives it.
     */
    public function __construct(
        private RecoveryCaseNotes $notes,
        private RecoveryReader $reader,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private IntegrationKeyService $integrationKeys,
    ) {}

    /**
     * Write it.
     *
     * @param  AddRecoveryCaseNoteRequest  $request  What the admin writes, and whether it records a contact.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     * @return RecoveryCaseNote|Refusal The note. A refusal: `permissionMissing` for a caller who is neither a
     *                                  person on file nor a key; `unavailable` for a key while the update
     *                                  that keeps it has not run.
     */
    public function __invoke(AddRecoveryCaseNoteRequest $request, RecoveryCase $recoveryCaseId): RecoveryCaseNote|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::permissionMissing(Permission::MoneyRecoveryCaseEdit);
        }
        $pending = $this->keyColumns->refusal($by, 'write notes on recovery cases', ['recovery_case_notes.written_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $note = $this->notes->add($recoveryCaseId, $by, $request->words(), $request->contact());

        return RecoveryCaseNote::of($note, $this->reader->payerOf($recoveryCaseId)->publicId(), $by->person, $this->integrationKeys->referenceOf($note->written_by_integration_key_id));
    }
}
