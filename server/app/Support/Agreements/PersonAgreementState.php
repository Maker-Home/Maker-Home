<?php

declare(strict_types=1);

namespace App\Support\Agreements;

use App\Enums\Agreements\AgreementSigner;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;

/**
 * Where one person stands in one agreement at a moment (docs/design.md AGR-2, AGR-3, AGR-8): its current
 * version, whether it is asked of the person, whether the person is current in it, the parts it takes for them, who still signs it for them, the day by which they must
 * sign it again, and each signature of theirs, the newest first, each with the number of the version it
 * signed, whether a merge voided it and whether it counts. Derived when asked, never stored.
 */
final readonly class PersonAgreementState
{
    /**
     * @param  Document  $agreement  The agreement.
     * @param  DocumentVersion  $currentVersion  Its current version.
     * @param  bool  $current  Whether the person is current in it.
     * @param  list<AgreementSignature>  $signatures  Their signatures of it, the newest first.
     * @param  array<int, int>  $versionNumbers  The number of each version signed, by the versions' row keys.
     * @param  list<AgreementSigner>  $signers  The parts it takes for them: the person, then a guardian for a
     *                                          person under 18.
     * @param  array<int, true>  $counting  The signatures that count toward their being current, by their row keys.
     * @param  array<int, true>  $voided  The signatures a merge voided, by their row keys: shown, never counted.
     * @param  ?string  $signAgainBy  The day, `Y-m-d`, by which they must sign it again: the earliest kept by a
     *                                version above the highest they signed; null for none.
     * @param  list<AgreementSigner>  $stillToSign  Who still signs it for them before they are current: the
     *                                              person, then a guardian for a person under 18; empty where
     *                                              they are current, or where it is not asked of them.
     * @param  bool  $asked  Whether it is asked of them now (AGR-4): read while they may read it as its audience.
     */
    public function __construct(
        public Document $agreement,
        public DocumentVersion $currentVersion,
        public bool $current,
        public array $signatures,
        public array $versionNumbers,
        public array $signers,
        public array $counting,
        public array $voided = [],
        public ?string $signAgainBy = null,
        public array $stillToSign = [],
        public bool $asked = true,
    ) {}
}
