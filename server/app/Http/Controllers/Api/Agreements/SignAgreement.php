<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Contracts\People\PersonRepository;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Http\Requests\Agreements\SignAgreementRequest;
use App\Http\Resources\Agreements\AgreementSignature;
use App\Models\People\Person;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementSignatures;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Refusal;

/**
 * Sign the current version of an agreement for a person (docs/design.md AGR-2, AGR-5, AGR-8): the person
 * for themselves, in the portal or on a screen handed over to them, or a guardian on record for a child
 * under 18, who is named on the signature. A person under 18 signs their own part and a guardian signs
 * theirs. A second signature of a part, of the version that part already counts by, is refused where the
 * agreement's signatures never expire, since it would change nothing. The signature is announced once
 * it commits.
 *
 * Who signs is read from the relationship through which the permission function says the caller reached
 * the person ({@see RecordAuthorization}), never from the token's scopes by itself: through the subject of a
 * hand-over's token it is the person's own hand on a handed-over screen, through `own` the person signs for
 * themselves, and through `guardian` the caller signs as the person's guardian.
 */
final readonly class SignAgreement
{
    /**
     * @param  AgreementDocuments  $repository  The agreements and their versions.
     * @param  AgreementSignatures  $signatures  Records the signature.
     * @param  PersonRepository  $people  The guardian, by the caller's id.
     * @param  RecordAuthorization  $authorization  Through which relationship the caller reached the person.
     */
    public function __construct(
        private AgreementDocuments $repository,
        private AgreementSignatures $signatures,
        private PersonRepository $people,
        private RecordAuthorization $authorization,
    ) {}

    /**
     * Sign it.
     *
     * @param  SignAgreementRequest  $request  The agreement, the version and the name as signed.
     * @param  Person  $personId  The person the path names, whom the signature is for.
     * @return AgreementSignature|Refusal A refusal: `unknownReference` naming `documentId` or
     *                                    `versionNumber` for an agreement or a version that is not on file;
     *                                    `versionNotCurrent` for a version that is not the current one;
     *                                    `audienceExcludes` naming the set for a person the agreement is not for;
     *                                    `guardianNeeded` for a guardian not on record for the person;
     *                                    `alreadySigned` for a part, the person's own or a guardian's,
     *                                    that counts already by this version of an agreement whose
     *                                    signatures never expire.
     *
     * @throws \LogicException When the caller reached the person through no relationship, which the
     *                         permission's catalogue row never lets through but for a key's grant.
     */
    public function __invoke(SignAgreementRequest $request, Person $personId): AgreementSignature|Refusal
    {
        $agreement = $this->repository->named(InputRecords::of($request), 'documentId');
        if ($agreement === null) {
            return new Refusal(RefusalCode::UnknownReference, 'There is no agreement with that id.', 'documentId names no document that must be signed and is not retired.', ['documentId' => 'No agreement has this id.']);
        }
        $version = $this->repository->findVersion($agreement, $request->versionNumber());
        if ($version === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That agreement has no version with that number.', 'versionNumber names no version of the agreement.', ['versionNumber' => 'The agreement has no such version.']);
        }
        $caller = Caller::of($request);
        $through = $this->authorization->listGrantingRelationships($caller, Permission::MembersAgreementSignatureMineCreate, $personId);
        $guardian = null;
        $place = AgreementSigningPlace::Portal;
        if (in_array(Relationship::ScopeSubject, $through, true)) {
            $place = AgreementSigningPlace::HandOver;
        } elseif (in_array(Relationship::Own, $through, true)) {
            $place = AgreementSigningPlace::Portal;
        } elseif (in_array(Relationship::Guardian, $through, true) && $caller->personId !== null) {
            $guardian = $this->people->find($caller->personId->value);
            if ($guardian === null) {
                throw new \LogicException('The caller\'s person is on file, as the permission function found them.');
            }
        } else {
            throw new \LogicException('members.agreementSignature.mine.create is reached through a relationship to the person alone.');
        }
        $toRecord = new RecordSignatureRequest($version, $personId, $request->nameAsSigned(), $place, $guardian);
        $signature = $this->signatures->alreadySigned($toRecord) ?? $this->signatures->recordSignature($toRecord);
        if ($signature instanceof Refusal) {
            return $signature;
        }

        // Signed now, it is judged at the moment it was given.
        $counting = $this->signatures->countingOf($personId, $agreement, $signature->signed_at->toDateTimeImmutable());

        return AgreementSignature::of($signature, $agreement->publicId(), $version->number, $this->signatures->peopleNamedBy([$signature]), isset($counting[$signature->id]));
    }
}
