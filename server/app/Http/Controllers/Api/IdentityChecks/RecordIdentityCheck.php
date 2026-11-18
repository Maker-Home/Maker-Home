<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IdentityChecks;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\IdentityChecks\RecordIdentityCheckRequest;
use App\Http\Resources\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\IdentityChecks\IdentityChecks;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Record an identity check (docs/design.md MEM-18): an admin's page of a person, or the instructor of an
 * orientation, calls it once the person's identity document has been looked at in person, before an access
 * card is handed over. It records the type of document, that the caller looked at it, and when; nothing
 * the document says, and no image. Recording a check is a permission of its own, and for a person only.
 * Nobody records a check of their own: a person's ID is checked by somebody else.
 * A repeat sent with the same idempotency key answers the first
 * check, and records one.
 */
final readonly class RecordIdentityCheck
{
    /**
     * @param  IdentityChecks  $checks  Records the check.
     * @param  PersonRecords  $people  The caller, who checked.
     */
    public function __construct(
        private IdentityChecks $checks,
        private PersonRecords $people,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordIdentityCheckRequest  $request  The type of document.
     * @param  Person  $personId  The person the path named, whose document it was.
     * @return IdentityCheck|Refusal A refusal with code `ownRecord` for the caller's own.
     *
     * @throws \LogicException When the caller names no person on file, which a call for a person only
     *                         never does.
     */
    public function __invoke(RecordIdentityCheckRequest $request, Person $personId): IdentityCheck|Refusal
    {
        if (Caller::of($request)->personId?->equals($personId->publicId()) === true) {
            return new Refusal(RefusalCode::OwnRecord, 'You cannot record your own ID check. Another admin does.', 'The path names the caller\'s own record, and nobody records their own identity check (MEM-18).');
        }
        $callerId = Caller::of($request)->signedInPersonId();
        $checkedBy = $callerId === null ? null : $this->people->find($callerId->value);
        if ($checkedBy === null) {
            throw new \LogicException('recordIdentityCheck is for a person only, and the caller is a person on file.');
        }
        $check = $this->checks->record($personId, $request->documentType(), $checkedBy);

        return IdentityCheck::of($check, $personId, $checkedBy);
    }
}
