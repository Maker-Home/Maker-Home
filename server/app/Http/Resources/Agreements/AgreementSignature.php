<?php

declare(strict_types=1);

namespace App\Http\Resources\Agreements;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Agreements\AgreementSignature as AgreementSignatureRecord;
use App\Models\People\Person;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * A signature, as the API gives it (docs/design.md AGR-2, AGR-8): the version signed, who signed it,
 * where and when, at a check-in tablet the type of credential shown and who had pointed it, the name as signed, the guardian who signed for a child, whether it was voided,
 * whether its scan is kept (AGR-7), and whether it counts toward its person being current now. It belongs to the person it is for, and is
 * given to a caller who may see that person's name, or not at all. The name as signed is the legal name as
 * typed or written (MEM-13), so it is given only to a caller who also sees the person's profile.
 */
final readonly class AgreementSignature implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The signature's id.
     * @param  PublicId  $personId  Whom it is for.
     * @param  PublicId  $documentId  The document that must be signed, the agreement signed.
     * @param  int  $versionNumber  The number of the version signed.
     * @param  ?PublicId  $guardianPersonId  The guardian on record who signed for a child; null where the
     *                                       person signed, or a parent or guardian not on record did.
     * @param  AgreementSigner  $signer  Who signed it: `person` for the person themselves, `guardian` for a
     *                                   parent or guardian of a person under 18, on record or not. A person
     *                                   under 18 is current only once both have signed.
     * @param  AgreementSigningPlace  $place  Where it was signed.
     * @param  ?AccessCredentialType  $credentialType  At a check-in tablet, the type of credential the
     *                                                 person showed to be checked in, kept as it was at
     *                                                 signing: `badge`, `classPass` or `accessCard`; null
     *                                                 where none was shown, and at every other place.
     * @param  string  $nameAsSigned  The name as typed by whoever signed: the legal name, given only to a
     *                                caller who sees the person's profile.
     * @param  \DateTimeInterface  $signedAt  When it was signed.
     * @param  bool  $voided  Whether it no longer counts: a merge voided it, because it was typed while
     *                        registering before the email address was confirmed (D214). It is still shown,
     *                        and never makes the person current.
     * @param  bool  $hasScan  Whether the scan of the paper it was signed on is kept, to be read with
     *                         readSignatureScan. Only a signature on paper has one, and only once it is
     *                         attached.
     * @param  bool  $counts  Whether it counts toward its person being current now, by the one rule of
     *                        current: not voided, of a version that still counts, not run out, and given
     *                        as the part the person's age now takes, so a person who has turned 18 since
     *                        counts neither their own signature of when they were under 18 nor a
     *                        guardian's. The guardian who signed is named from a signature that counts.
     * @param  ?PersonSummary  $pointedBy  At a check-in tablet, the person who had pointed the tablet at
     *                                     the class at the moment of signing, kept as it was then, named as
     *                                     their record says now; null where nobody on record had, and at
     *                                     every other place. Given only to a caller who sees what admins
     *                                     record of the person, and left out where the caller may not see
     *                                     the name of the person who pointed it.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $documentId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public int $versionNumber,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?PublicId $guardianPersonId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public AgreementSigner $signer,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public AgreementSigningPlace $place,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?AccessCredentialType $credentialType,
        #[Visibility(VisibilityClass::Profile)] public string $nameAsSigned,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public \DateTimeInterface $signedAt,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public bool $voided,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public bool $hasScan,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public bool $counts,
        #[Visibility(VisibilityClass::Admin)] public ?PersonSummary $pointedBy,
    ) {}

    /**
     * The answer for a signature.
     *
     * @param  AgreementSignatureRecord  $signature  The signature.
     * @param  PublicId  $documentId  The document that must be signed it is of.
     * @param  int  $versionNumber  The number of the version it signed.
     * @param  array<int, Person>  $people  Each person it names, by their row keys.
     * @param  bool  $counts  Whether it counts toward its person being current now.
     * @param  bool  $voided  Whether a merge voided it.
     * @param  bool  $hasScan  Whether its scan is kept.
     *
     * @throws \LogicException When a person it names is missing or their id is not a public id, which
     *                         only a broken lookup gives.
     */
    public static function of(AgreementSignatureRecord $signature, PublicId $documentId, int $versionNumber, array $people, bool $counts, bool $voided = false, bool $hasScan = false): self
    {
        return new self(
            $signature->publicId(),
            self::idOf($people, $signature->person_id),
            $documentId,
            $versionNumber,
            $signature->guardian_person_id === null ? null : self::idOf($people, $signature->guardian_person_id),
            $signature->signer(),
            $signature->place,
            $signature->credential_type,
            $signature->name_as_signed,
            $signature->signed_at,
            $voided,
            $hasScan,
            $counts,
            $signature->pointed_by_person_id === null ? null : PersonSummary::of(self::personOf($people, $signature->pointed_by_person_id)),
        );
    }

    /**
     * The person the signature is for.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }

    /**
     * The public id of a person a signature names.
     *
     * @param  array<int, Person>  $people  The people, by row key.
     * @param  int  $personKey  The person's row key.
     *
     * @throws \LogicException When the person is missing.
     */
    private static function idOf(array $people, int $personKey): PublicId
    {
        return self::personOf($people, $personKey)->publicId();
    }

    /**
     * A person a signature names.
     *
     * @param  array<int, Person>  $people  The people, by row key.
     * @param  int  $personKey  The person's row key.
     *
     * @throws \LogicException When the person is missing.
     */
    private static function personOf(array $people, int $personKey): Person
    {
        return $people[$personKey] ?? throw new \LogicException('Each person a signature names is looked up before it is answered.');
    }
}
