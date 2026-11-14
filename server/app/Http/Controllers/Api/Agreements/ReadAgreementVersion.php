<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Http\Resources\Agreements\AgreementVersion;
use App\Models\Agreements\Agreement as AgreementRecord;
use App\Models\Agreements\AgreementVersion as AgreementVersionRecord;
use App\Services\Agreements\AgreementBook;

/**
 * Read one version of an agreement with its exact text (docs/design.md AGR-1, AGR-2): what a person reads
 * before signing, and what an earlier signature signed. Anyone may read it.
 */
final readonly class ReadAgreementVersion
{
    /**
     * @param  AgreementBook  $book  The agreements and their versions.
     */
    public function __construct(private AgreementBook $book) {}

    /**
     * The version.
     *
     * @param  AgreementRecord  $agreementKey  The agreement the path names.
     * @param  AgreementVersionRecord  $agreementVersionNumber  The version the path names.
     */
    public function __invoke(AgreementRecord $agreementKey, AgreementVersionRecord $agreementVersionNumber): AgreementVersion
    {
        $current = $this->book->currentVersions([$agreementKey])[$agreementKey->id];

        return AgreementVersion::of($agreementKey, $agreementVersionNumber, $current->id === $agreementVersionNumber->id);
    }
}
