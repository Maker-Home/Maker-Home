<?php

declare(strict_types=1);

namespace App\Http\Resources\Agreements;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * Where one person stands in one agreement (docs/design.md AGR-2, AGR-3, AGR-8, POR-9): whether they are
 * current in it now, its current version, and each of their signatures of it, the newest first. Being
 * current is derived when asked: a signature counts until it runs out, where the agreement's signatures
 * run out, and one a guardian gave counts only while the person is under 18.
 */
final readonly class PersonAgreement implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $personId  The person.
     * @param  string  $agreementKey  The agreement's key.
     * @param  string  $name  The agreement's name.
     * @param  int  $currentVersionNumber  The number of the version the person signs now.
     * @param  bool  $current  Whether the person is current in it now.
     * @param  list<AgreementSignature>  $signatures  Their signatures of it, the newest first.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public string $agreementKey,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public string $name,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public int $currentVersionNumber,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public bool $current,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public array $signatures,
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
