<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Contracts\People\Minors;
use App\Contracts\People\PersonRecords;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Agreements\RecordPaperSignatureRequest;
use App\Http\Resources\Agreements\AgreementSignature;
use App\Http\Resources\Agreements\PaperSignatures;
use App\Models\Agreements\AgreementSignature as AgreementSignatureRecord;
use App\Models\People\Person;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\HoldingNames;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Record an agreement signed on paper against a person (docs/design.md AGR-2, AGR-7, AGR-8), called by an
 * admin's page of the person when a paper form is entered, or by a key that brings forms already on file
 * across. Each signature on it is one more signature, with the place `paper`, the day on the paper as its
 * moment, and the name as written there, and it is announced as any other. Any version of the agreement
 * may be named, and any day up to today: the paper, whose scan is attached next, is the evidence.
 *
 * A person under 18 has two parts on the paper (AGR-8): their own, and a parent or guardian's, the
 * guardian on record named, or one not on record by the name alone, recorded as the door's signature is.
 * Either may be left out, so an old form with one name comes across as the one part it is, and the person
 * is current only once both parts count. Both given are recorded in the one transaction, each a signature
 * of its own, the person's first. A part that counts already is refused, as signing in the portal refuses
 * it. For a person 18 or older the paper carries their own signature alone, as it always has. Who
 * recorded it, and when, is in the audit trail. Nothing recorded is ever changed or removed.
 */
final readonly class RecordPaperSignature
{
    /**
     * @param  AgreementDocuments  $book  The agreements and their versions.
     * @param  AgreementSignatures  $signatures  Records the signature.
     * @param  PersonRecords  $people  The guardian the body names.
     * @param  HoldingNames  $names  Whether the caller may name the guardian.
     * @param  MembershipDays  $days  The moment of the day on the paper.
     * @param  Minors  $minors  Whether the person is under 18 now, as every agreement's rule reads it.
     */
    public function __construct(
        private AgreementDocuments $book,
        private AgreementSignatures $signatures,
        private PersonRecords $people,
        private HoldingNames $names,
        private MembershipDays $days,
        private Minors $minors,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordPaperSignatureRequest  $request  The agreement, the version, the day, and each part's name, with the guardian.
     * @param  Person  $personId  The person the path names, whom the signatures are for.
     * @return PaperSignatures|Refusal A refusal: `unknownReference` naming `documentId`,
     *                                 `versionNumber` or `guardianPersonId` for one that is not on file,
     *                                 or a guardian whose name the caller may not see; `guardianNeeded`
     *                                 for a parent or guardian's part of a person who was not under 18
     *                                 on the day, or a guardian who is not on record for them;
     *                                 `alreadySigned` for a part of a person under 18 that counts
     *                                 already by this version.
     */
    public function __invoke(RecordPaperSignatureRequest $request, Person $personId): PaperSignatures|Refusal
    {
        $agreement = $this->book->find($request->documentId());
        if ($agreement === null) {
            return new Refusal(RefusalCode::UnknownReference, 'There is no agreement with that id.', 'documentId names no document that must be signed and is not retired.', ['documentId' => 'No agreement has this id.']);
        }
        $version = $this->book->findVersion($agreement, $request->versionNumber());
        if ($version === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That agreement has no version with that number.', 'versionNumber names no version of the agreement.', ['versionNumber' => 'The agreement has no such version.']);
        }
        $guardian = null;
        $guardianId = $request->guardianPersonId();
        if ($guardianId !== null) {
            $guardian = $this->people->find($guardianId);
            if ($guardian === null || ! ($this->names->shownTo(Caller::of($request)))($guardian)) {
                return new Refusal(RefusalCode::UnknownReference, 'That guardian could not be found.', 'guardianPersonId names no person the caller may see.', ['guardianPersonId' => 'No person with this id could be found.']);
            }
        }
        $signedAt = $this->days->momentOf($request->signedOn());
        $parts = [];
        $ownName = $request->nameAsSigned();
        if ($ownName !== null) {
            $parts[] = new SignatureToRecord($version, $personId, $ownName, AgreementSigningPlace::Paper, null, $signedAt);
        }
        $guardianName = $request->guardianNameAsSigned();
        if ($guardianName !== null) {
            $parts[] = new SignatureToRecord($version, $personId, $guardianName, AgreementSigningPlace::Paper, $guardian, $signedAt, null, $guardian === null);
        }
        // A part that counts already is refused for a person under 18 alone: an adult's paper is taken as it always was.
        if ($this->minors->isUnder18($personId)) {
            foreach ($parts as $part) {
                $refusal = $this->signatures->alreadySigned($part);
                if ($refusal !== null) {
                    return $refusal;
                }
            }
        }
        $recorded = [];
        foreach ($parts as $part) {
            $signature = $this->signatures->record($part);
            if ($signature instanceof Refusal) {
                return $signature;
            }
            $recorded[] = $signature;
        }
        $people = $this->signatures->peopleNamedBy($recorded);
        $counting = $this->signatures->countingOf($personId, $agreement, $this->days->now());

        return new PaperSignatures(array_map(static fn (AgreementSignatureRecord $signature): AgreementSignature => AgreementSignature::of($signature, $agreement->publicId(), $version->number, $people, isset($counting[$signature->id])), $recorded));
    }
}
