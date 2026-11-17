<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Contracts\People\PersonRecords;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Agreements\RecordPaperSignatureRequest;
use App\Http\Resources\Agreements\AgreementSignature;
use App\Models\People\Person;
use App\Services\Agreements\AgreementBook;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\HoldingNames;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Record an agreement signed on paper against a person (docs/design.md AGR-2, AGR-7, AGR-8), called by an
 * admin's page of the person when a paper form is entered, or by a key that brings forms already on file
 * across. It is one more signature, with the place `paper`, the day on the paper as its moment, and the
 * name as written there, and it is announced as any other. Any version of the agreement may be named,
 * and any day up to today: the paper, whose scan is attached next, is the evidence. A person under 18
 * signs through a guardian on record, who is named; who recorded it, and when, is in the audit trail.
 * Nothing recorded is ever changed or removed.
 */
final readonly class RecordPaperSignature
{
    /**
     * @param  AgreementBook  $book  The agreements and their versions.
     * @param  AgreementSignatures  $signatures  Records the signature.
     * @param  PersonRecords  $people  The guardian the body names.
     * @param  HoldingNames  $names  Whether the caller may name the guardian.
     * @param  MembershipDays  $days  The moment of the day on the paper.
     */
    public function __construct(
        private AgreementBook $book,
        private AgreementSignatures $signatures,
        private PersonRecords $people,
        private HoldingNames $names,
        private MembershipDays $days,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordPaperSignatureRequest  $request  The agreement, the version, the day, the name and the guardian.
     * @param  Person  $personId  The person the path names, whom the signature is for.
     * @return AgreementSignature|Refusal A refusal: `unknownReference` naming `agreementKey`,
     *                                    `versionNumber` or `guardianPersonId` for one that is not on file,
     *                                    or a guardian whose name the caller may not see; `guardianNeeded`
     *                                    for a person under 18 named with no guardian, or a guardian who
     *                                    is not on record for them.
     */
    public function __invoke(RecordPaperSignatureRequest $request, Person $personId): AgreementSignature|Refusal
    {
        $agreement = $this->book->find($request->agreementKey());
        if ($agreement === null) {
            return new Refusal(RefusalCode::UnknownReference, 'There is no agreement with that key.', 'agreementKey names no agreement.', ['agreementKey' => 'No agreement has this key.']);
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
        $signature = $this->signatures->record(new SignatureToRecord($version, $personId, $request->nameAsSigned(), AgreementSigningPlace::Paper, $guardian, $signedAt));
        if ($signature instanceof Refusal) {
            return $signature;
        }

        return AgreementSignature::of($signature, $agreement->key, $version->number, $this->signatures->peopleNamedBy([$signature]));
    }
}
