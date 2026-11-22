<?php

declare(strict_types=1);

namespace App\Http\Resources\Agreements;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * Where one person stands in one agreement (docs/design.md AGR-2, AGR-3, AGR-8, POR-9): whether they are
 * current in it now, the parts it takes for them, who still signs it for them, its current version, the day by which they must sign
 * it again, and each of their signatures of it, the newest first. Being current is derived when asked: a
 * signature counts until it runs out, where the agreement's signatures run out; one of a version stops
 * counting from the day a later version requires everyone to sign again; and a person under 18 needs
 * both their own and a guardian's, while an adult needs their own, given as an adult.
 */
final readonly class PersonAgreement implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $personId  The person.
     * @param  PublicId  $documentId  The document that must be signed, the agreement, by which its versions are read.
     * @param  string  $title  The title of the version the agreement stands at.
     * @param  int  $currentVersionNumber  The number of the version the person signs now.
     * @param  bool  $current  Whether the person is current in it now.
     * @param  list<AgreementSigner>  $stillToSign  Who still signs it before the person is current now: `person` for the person themselves, `guardian` for a parent or guardian of a person under 18. Empty where they are current; for an adult never more than `person`.
     * @param  list<AgreementSigner>  $signers  The parts it takes for the person now, in this order: `person` alone for an adult, and `person` then `guardian` for a person under 18. `stillToSign` is always among them, so each part not in it is signed.
     * @param  ?string  $signAgainBy  The day by which the person must sign it again: the earliest day kept by a version numbered above the highest one they signed, given whether that day has come or not, since `current` says whether they are current now. Null where no such version requires everyone to sign again, and where they have no signature that is not voided.
     * @param  list<AgreementSignature>  $signatures  Their signatures of it, the newest first.
     * @param  bool  $waiver  Whether it is the liability waiver: the agreement the setting `eventWaiverAgreement` names, which events and doors ask (AGR-4).
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $documentId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public string $title,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public int $currentVersionNumber,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public bool $current,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public array $stillToSign,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public array $signers,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $signAgainBy,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public array $signatures,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public bool $waiver,
    ) {}

    /**
     * The person it is about.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
