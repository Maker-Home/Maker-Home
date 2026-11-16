<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Memberships\StandingCondition;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementSignatureVoid;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Memberships\CoverStart;

/**
 * Agreements hold a membership at pending until they are signed (docs/design.md MEM-6, MIG-24, R188, the
 * plan's decision 44).
 *
 * A cover is held only until each agreement it is held to ({@see AgreementHolds}, the one answer to
 * which: those required on the day it began, where it began on or after the day agreements took effect
 * here, {@see AgreementsSettings::HOLD_MEMBERSHIPS_FROM}) has been signed once for that person, by a
 * moment no later than the one asked about. Once signed, nothing returns the person to pending: not a
 * guardian's signature that stops counting at 18, not one that runs out, not a new version, not a new
 * agreement. A person can so be not current and still in good standing. With the setting empty, nobody is
 * held.
 *
 * The signatures are read from the times kept, so a day in the past is answered by who had signed by
 * then; which agreements a cover is held to is read from the agreements and the setting as they are now
 * (a hold switched off and on again holds from its new day). Every cover asked about is answered in three
 * reads.
 */
final readonly class AgreementStandingCondition implements StandingCondition
{
    /**
     * @param  AgreementHolds  $holds  Which agreements a cover is held to.
     */
    public function __construct(private AgreementHolds $holds) {}

    /**
     * The covers held at pending at a moment.
     *
     * @param  list<CoverStart>  $covers  Each person with the day their cover began.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<CoverStart>
     */
    #[\Override]
    public function heldPending(array $covers, \DateTimeImmutable $at): array
    {
        $required = $covers === [] ? [] : $this->holds->requiredFrom();
        if ($required === []) {
            return [];
        }
        $earliest = min($required);
        $covers = array_values(array_filter($covers, static fn (CoverStart $cover): bool => $cover->beganOn >= $earliest));
        if ($covers === []) {
            return [];
        }
        $signed = $this->signedBy(array_values(array_unique(array_map(static fn (CoverStart $cover): int => $cover->personKey, $covers))), $at);
        $held = [];
        foreach ($covers as $cover) {
            foreach ($required as $agreementId => $requiredFrom) {
                if ($requiredFrom <= $cover->beganOn && ! isset($signed[$cover->personKey][$agreementId])) {
                    $held[] = $cover;

                    continue 2;
                }
            }
        }

        return $held;
    }

    /**
     * The agreements each of some people has a signature of, made by a moment, whoever signed it and
     * whether or not it still counts for currency, but for one a merge voided, which was never theirs.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, array<int, true>> By the people's row keys, then by the agreements'.
     */
    private function signedBy(array $personKeys, \DateTimeImmutable $at): array
    {
        $rows = AgreementSignature::query()
            ->join('agreement_versions', 'agreement_versions.id', '=', 'agreement_signatures.agreement_version_id')
            ->whereIn('agreement_signatures.person_id', $personKeys)
            ->where('agreement_signatures.signed_at', '<=', $at->format(AgreementSignatures::MOMENT_FORMAT))
            ->whereNotIn('agreement_signatures.id', AgreementSignatureVoid::query()->select('agreement_signature_id'))
            ->distinct()
            ->get(['agreement_signatures.person_id', 'agreement_versions.agreement_id']);
        $signed = [];
        foreach ($rows as $row) {
            $signed[(int) $row->getAttribute('person_id')][(int) $row->getAttribute('agreement_id')] = true;
        }

        return $signed;
    }
}
