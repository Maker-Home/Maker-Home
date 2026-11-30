<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IdentityChecks;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\IdentityChecks\RecordIdentityCheckRequest;
use App\Http\Resources\IdentityChecks\IdentityCheck;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Services\IdentityChecks\LegalNameAcceptance;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Record an identity check (docs/design.md MEM-18): an admin's page of a person, or the onboarding tool,
 * calls it, by a role alone, once the person's identity document has been looked at in person, before an
 * access card is handed over. It records the type of document, that the caller looked at it, and when; nothing
 * the document says, and no image. Recording a check is a permission of its own. Nobody records a check
 * of their own: a person's ID is checked by somebody else, so nobody accepts their own legal name. An
 * integration key given the permission records a check, which names the key as who recorded it (API-22),
 * and a key never records its maker's, since it acts within its maker's authority. A key's check counts as
 * an admin's does. Until the migration that keeps the key has run, a key is refused as unavailable. Where the government ID shows another legal name than the one on record, the checker
 * sends it, and it is written before the check, needing no other permission; the import source's charge
 * of the details does not refuse it, since the person was seen with the ID (MEM-13). A repeat sent with
 * the same idempotency key answers the first check, and records one.
 */
final readonly class RecordIdentityCheck
{
    /**
     * @param  LegalNameAcceptance  $checks  Records the check, with the legal name where one is sent.
     * @param  ActedByCaller  $actors  Who checked: the person signed in, or an integration key.
     * @param  ResponsiblePerson  $responsible  Whether the record is the caller's own, or a key's maker's.
     * @param  KeyColumns  $keyColumns  Whether a check keeps the key yet.
     */
    public function __construct(
        private LegalNameAcceptance $checks,
        private ActedByCaller $actors,
        private ResponsiblePerson $responsible,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordIdentityCheckRequest  $request  The type of document, and the legal name.
     * @param  Person  $personId  The person the path named, whose document it was.
     * @return IdentityCheck|Refusal A refusal with code `ownRecord` for the caller's own, or a key's
     *                               maker's; `legalNameLocked` for a legal name other than one an earlier
     *                               check accepted; `unavailable` for a key while the update that keeps it
     *                               has not run.
     */
    public function __invoke(RecordIdentityCheckRequest $request, Person $personId): IdentityCheck|Refusal
    {
        $caller = Caller::of($request);
        if ($caller->personId?->equals($personId->publicId()) === true) {
            return self::own();
        }
        $checkedBy = $this->actors->signedIn($caller);
        if ($checkedBy === null) {
            return StandardRefusals::noCredential();
        }
        if ($checkedBy->isKey() && $this->responsible->is($checkedBy, $personId->id)) {
            return self::own();
        }
        $pending = $this->keyColumns->refusal($checkedBy, 'record ID checks', ['identity_checks.checked_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $check = $this->checks->record($personId, $request->documentType(), $checkedBy, $request->legalName());
        if ($check instanceof Refusal) {
            return $check;
        }

        return IdentityCheck::of($check, $personId, $checkedBy->person, Reference::ofAny($checkedBy->key));
    }

    /**
     * The refusal of a check of the caller's own record, or of the record of the maker of the key that calls.
     */
    private static function own(): Refusal
    {
        return new Refusal(RefusalCode::OwnRecord, 'You cannot record your own ID check. Another admin does.', 'The path names the caller\'s own record, or the record of the person who made the integration key that calls, and nobody records their own identity check (MEM-18).');
    }
}
