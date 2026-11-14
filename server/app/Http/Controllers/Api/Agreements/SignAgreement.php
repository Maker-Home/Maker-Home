<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Contracts\People\PersonRecords;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\Agreements\SignAgreementRequest;
use App\Http\Resources\Agreements\AgreementSignature;
use App\Models\People\Person;
use App\Services\Agreements\AgreementBook;
use App\Services\Agreements\AgreementSignatures;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Sign the current version of an agreement for a person (docs/design.md AGR-2, AGR-5, AGR-8): the person
 * for themselves, in the portal or on a screen handed over to them, or a guardian on record for a child
 * under 18, who is named on the signature. A person under 18 does not sign for themselves. The signature
 * is announced once it commits.
 *
 * Who signs is read from the caller: a hand-over's token is the person's own hand, and a person signed in
 * as themselves signs for themselves; anyone else the permission function let through reached the person
 * as their guardian, and signs as one.
 */
final readonly class SignAgreement
{
    /**
     * @param  AgreementBook  $book  The agreements and their versions.
     * @param  AgreementSignatures  $signatures  Records the signature.
     * @param  PersonRecords  $people  The guardian, by the caller's id.
     */
    public function __construct(
        private AgreementBook $book,
        private AgreementSignatures $signatures,
        private PersonRecords $people,
    ) {}

    /**
     * Sign it.
     *
     * @param  SignAgreementRequest  $request  The agreement, the version and the name as signed.
     * @param  Person  $personId  The person the path names, whom the signature is for.
     * @return AgreementSignature|Refusal A refusal: `unknownReference` naming `agreementKey` or
     *                                    `versionNumber` for an agreement or a version that is not on file;
     *                                    `versionNotCurrent` for a version that is not the current one;
     *                                    `guardianNeeded` for a person under 18 signing for themselves.
     *
     * @throws \LogicException When the caller has no person, which a relationship never lets through.
     */
    public function __invoke(SignAgreementRequest $request, Person $personId): AgreementSignature|Refusal
    {
        $agreement = $this->book->find($request->agreementKey());
        if ($agreement === null) {
            return new Refusal(RefusalCode::UnknownReference, 'There is no agreement with that key.', 'agreementKey names no agreement.', ['agreementKey' => 'No agreement has this key.']);
        }
        $version = $this->book->findVersion($agreement, $request->versionNumber());
        if ($version === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That agreement has no version with that number.', 'versionNumber names no version of the agreement.', ['versionNumber' => 'The agreement has no such version.']);
        }
        $caller = Caller::of($request);
        $guardian = null;
        $place = AgreementSigningPlace::Portal;
        if (in_array(TokenScope::HandOver, $caller->scopes, true)) {
            $place = AgreementSigningPlace::HandOver;
        } elseif ($caller->personId === null) {
            throw new \LogicException('members.agreement.sign is reached through a relationship to the person alone.');
        } elseif (! $caller->personId->equals($personId->publicId())) {
            $guardian = $this->people->find($caller->personId->value);
            if ($guardian === null) {
                throw new \LogicException('The caller\'s person is on file, as the permission function found them.');
            }
        }
        $signature = $this->signatures->record(new SignatureToRecord($version, $personId, $request->nameAsSigned(), $place, $guardian));
        if ($signature instanceof Refusal) {
            return $signature;
        }

        return AgreementSignature::of($signature, $agreement->key, $version->number, $this->signatures->peopleNamedBy([$signature]));
    }
}
