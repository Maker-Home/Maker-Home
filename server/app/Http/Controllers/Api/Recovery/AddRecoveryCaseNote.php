<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Recovery\AddRecoveryCaseNoteRequest;
use App\Http\Resources\Recovery\RecoveryCaseNote;
use App\Models\Recovery\RecoveryCase;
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
 * named on it. A repeat under the same `Idempotency-Key` writes nothing more.
 */
final readonly class AddRecoveryCaseNote
{
    /**
     * @param  RecoveryCaseNotes  $notes  Writes it.
     * @param  RecoveryReader  $reader  The case's payer.
     * @param  PersonRecords  $people  The admin.
     */
    public function __construct(
        private RecoveryCaseNotes $notes,
        private RecoveryReader $reader,
        private PersonRecords $people,
    ) {}

    /**
     * Write it.
     *
     * @param  AddRecoveryCaseNoteRequest  $request  What the admin writes, and whether it records a contact.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     * @return RecoveryCaseNote|Refusal The note. A refusal with code `permissionMissing` for a key alone,
     *                                  since a note names the admin who wrote it.
     */
    public function __invoke(AddRecoveryCaseNoteRequest $request, RecoveryCase $recoveryCaseId): RecoveryCaseNote|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $admin = $callerId === null ? null : $this->people->find($callerId->value);
        if ($admin === null) {
            return StandardRefusals::permissionMissing(Permission::MoneyRecoveryWork);
        }
        $note = $this->notes->add($recoveryCaseId, $admin, $request->words(), $request->contact());

        return RecoveryCaseNote::of($note, $this->reader->payerOf($recoveryCaseId)->publicId(), $admin);
    }
}
