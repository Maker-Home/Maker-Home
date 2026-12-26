<?php

declare(strict_types=1);

namespace App\Http\Resources\Agreements;

use App\Contracts\PersonRecordResource;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Contract\StringFormat;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * Where one person stands in one agreement (AGR-2, AGR-3, AGR-4, AGR-8, POR-9): whether it is
 * asked of them now, whether they are current in it now, the parts it takes for them, who still signs it for them, its current version, the day by which they must sign
 * it again, and each of their signatures of it, the newest first. Being current is derived when asked: a
 * signature counts until it runs out, where the agreement's signatures run out; one of a version stops
 * counting from the day a later version requires everyone to sign again; and a person under 18 needs
 * both their own and a guardian's, while an adult needs their own, given as an adult.
 */
#[Example(['personId' => 'Lt4wQ9zN', 'documentId' => 'Jx4pS9mC', 'title' => 'Shop safety agreement', 'currentVersionNumber' => 2, 'asked' => true, 'current' => false, 'stillToSign' => ['person'], 'signers' => ['person'], 'signAgainBy' => null])]
final readonly class PersonAgreement implements PersonRecordResource
{
    /**
     * @param  PublicId  $personId  The person.
     * @param  PublicId  $documentId  The document that must be signed, the agreement, by which its versions are read.
     * @param  string  $title  The title of the version the agreement stands at.
     * @param  int  $currentVersionNumber  The number of the version the person signs now.
     * @param  bool  $asked  Whether it is asked of the person now: true while they may read it as its audience, everyone or the people in its set. It is signed only where this is true. False for a retired agreement, and for one listed because the person signed it while it was asked of them.
     * @param  bool  $current  Whether the person is current in it now, whether or not it is asked of them.
     * @param  list<AgreementSigner>  $stillToSign  Who still signs it before the person is current now: `person` for the person themselves, `guardian` for a parent or guardian of a person under 18. Empty where they are current, and where it is not asked of them; for an adult never more than `person`.
     * @param  list<AgreementSigner>  $signers  The parts it takes for the person now, in this order: `person` alone for an adult, and `person` then `guardian` for a person under 18. `stillToSign` is always among them, so each part not in it is signed.
     * @param  ?string  $signAgainBy  The day by which the person must sign it again: the earliest day kept by a version numbered above the highest one they signed, given whether that day has come or not, since `current` says whether they are current now. Null where no such version requires everyone to sign again, and where they have no signature that is not voided.
     * @param  list<AgreementSignature>  $signatures  Their signatures of it, the newest first.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $personId,
        #[AlwaysPresent] public PublicId $documentId,
        #[AlwaysPresent] public string $title,
        #[AlwaysPresent] public int $currentVersionNumber,
        #[AlwaysPresent] #[Derived] public bool $asked,
        #[AlwaysPresent] #[Derived] public bool $current,
        #[AlwaysPresent] #[Derived] public array $stillToSign,
        #[AlwaysPresent] #[Derived] public array $signers,
        #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $signAgainBy,
        #[AlwaysPresent] public array $signatures,
    ) {}

    /**
     * The person it is about.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
