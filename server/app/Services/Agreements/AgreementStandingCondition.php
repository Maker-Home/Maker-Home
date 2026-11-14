<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Memberships\StandingCondition;
use App\Contracts\SettingsReader;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementVersion;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Memberships\CoverStart;

/**
 * Agreements hold a membership at pending until they are signed (docs/design.md MEM-6, MIG-24, R188, the
 * plan's decision 44).
 *
 * A cover is held only where it began on or after the day agreements took effect here
 * ({@see AgreementsSettings::HOLD_MEMBERSHIPS_FROM}), and then only until each agreement that was required
 * on the day it began has been signed once for that person, by a moment no later than the one asked
 * about. An agreement was required on a day when it held memberships from then or before and had a
 * version in effect by then. Once signed, nothing returns the person to pending: not a guardian's
 * signature that stops counting at 18, not one that runs out, not a new version, not a new agreement. A
 * person can so be not current and still in good standing. With the setting empty, nobody is held.
 *
 * Everything is read from the times kept, so a day in the past is answered as it stood then, and every
 * cover asked about is answered in three reads.
 */
final readonly class AgreementStandingCondition implements StandingCondition
{
    /**
     * @param  SettingsReader  $settings  The day agreements took effect here.
     * @param  MembershipDays  $days  The organization's day of a version's taking effect.
     */
    public function __construct(
        private SettingsReader $settings,
        private MembershipDays $days,
    ) {}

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
        $from = $this->settings->text(AgreementsSettings::HOLD_MEMBERSHIPS_FROM);
        if ($from === '') {
            return [];
        }
        $covers = array_values(array_filter($covers, static fn (CoverStart $cover): bool => $cover->beganOn >= $from));
        $required = $covers === [] ? [] : $this->requiredFrom();
        if ($required === []) {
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
     * Each agreement that holds memberships, with the first day it was required: the later of the day it
     * holds them from and the day its first version took effect.
     *
     * @return array<int, string> Days, `Y-m-d`, by the agreements' row keys.
     */
    private function requiredFrom(): array
    {
        $holding = Agreement::query()->whereNotNull('holds_memberships_from')->get();
        if ($holding->isEmpty()) {
            return [];
        }
        $firstVersions = [];
        foreach (AgreementVersion::query()->whereIn('agreement_id', $holding->modelKeys())->where('number', 1)->get() as $version) {
            $firstVersions[$version->agreement_id] = $this->days->dayOf($version->takes_effect_at);
        }
        $required = [];
        foreach ($holding as $agreement) {
            if (isset($firstVersions[$agreement->id]) && $agreement->holds_memberships_from !== null) {
                $required[$agreement->id] = max($agreement->holds_memberships_from, $firstVersions[$agreement->id]);
            }
        }

        return $required;
    }

    /**
     * The agreements each of some people has a signature of, made by a moment, whoever signed it and
     * whether or not it still counts.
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
            ->distinct()
            ->get(['agreement_signatures.person_id', 'agreement_versions.agreement_id']);
        $signed = [];
        foreach ($rows as $row) {
            $signed[(int) $row->getAttribute('person_id')][(int) $row->getAttribute('agreement_id')] = true;
        }

        return $signed;
    }
}
