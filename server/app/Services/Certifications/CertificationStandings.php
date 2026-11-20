<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Enums\Certifications\CertificationState;
use App\Models\Certifications\Certification;
use App\Support\Certifications\CertificationStanding;

/**
 * The one place where a holding of a certification stands is worked out (docs/design.md CERT-6, CERT-7,
 * CERT-9, P6): from its last grant's period and the certification's figures, for any day, and never
 * stored. Everything that asks where a holding stands asks this class, and the list's filter by state is
 * the same rule written as SQL here beside it.
 *
 * A period of N days counts its first day from the later of the day its grant gives and the day a change
 * of the certification's validity period took effect, and runs N days, both ends included: it is current
 * up to the day renewal opens, `renewal_opens_days` before its last day, then due for renewal to its last
 * day; then expired for `renewable_days_after_expiry` days, while it may still be renewed; then lapsed. A
 * day before the period's first, which only a renewal made early gives, is current, since the period
 * before it runs to the day before. A certification with no validity period is always current. A revoked
 * holding is revoked, whatever its dates.
 *
 * A renewal's period starts the day after the old period's last, early or late (CERT-7); a first grant's,
 * and one after a lapse, the day it is made.
 */
final readonly class CertificationStandings
{
    /** The SQL of the first day of a holding's last grant's period, for a query that reads `certification_holdings`. */
    private const string LAST_START = '(SELECT last_grant.period_starts_on FROM certification_grants last_grant WHERE last_grant.certification_holding_id = certification_holdings.id ORDER BY last_grant.id DESC LIMIT 1)';

    /**
     * Where a holding stands on a day.
     *
     * @param  Certification  $certification  What it holds.
     * @param  string  $periodStartsOn  The first day its last grant gives, `Y-m-d`.
     * @param  bool  $revoked  Whether it is revoked.
     * @param  string  $today  The day asked about, `Y-m-d`.
     */
    public function standing(Certification $certification, string $periodStartsOn, bool $revoked, string $today): CertificationStanding
    {
        $from = $certification->validity_applies_from !== null && $certification->validity_applies_from > $periodStartsOn ? $certification->validity_applies_from : $periodStartsOn;
        if ($certification->validity_days === null) {
            return new CertificationStanding($revoked ? CertificationState::Revoked : CertificationState::Current, $from, null, null, null);
        }
        $until = self::plus($from, $certification->validity_days - 1);
        $opens = max($from, self::plus($until, 1 - $certification->renewal_opens_days));
        $lastRenewable = self::plus($until, $certification->renewable_days_after_expiry);
        $state = match (true) {
            $revoked => CertificationState::Revoked,
            $today < $opens => CertificationState::Current,
            $today <= $until => CertificationState::DueForRenewal,
            $today <= $lastRenewable => CertificationState::Expired,
            default => CertificationState::Lapsed,
        };

        return new CertificationStanding($state, $from, $until, $opens, $lastRenewable);
    }

    /**
     * The first day of the period a grant made on a day gives a holding that stands so: the day after the
     * old period's last for one due for renewal or expired, and the day itself for anything else.
     *
     * @param  CertificationStanding  $standing  Where the holding stands that day.
     * @param  string  $today  The day the grant is made, `Y-m-d`.
     */
    public function renewalStartsOn(CertificationStanding $standing, string $today): string
    {
        $renews = $standing->validUntil !== null && in_array($standing->state, [CertificationState::DueForRenewal, CertificationState::Expired], true);

        return $renews ? self::plus($standing->validUntil, 1) : $today;
    }

    /**
     * The same rule as {@see standing()} as an SQL condition: the holdings that stand so on a day, for a
     * query that reads `certification_holdings` joined to `certifications`.
     *
     * @param  CertificationState  $state  The state.
     * @param  string  $today  The day asked about, `Y-m-d`.
     * @return array{0: literal-string, 1: list<string>} The condition and its bindings.
     */
    public function condition(CertificationState $state, string $today): array
    {
        $from = 'GREATEST('.self::LAST_START.', COALESCE(certifications.validity_applies_from, '.self::LAST_START.'))';
        $until = "({$from} + certifications.validity_days - 1)";
        $opens = "GREATEST({$from}, {$until} - certifications.renewal_opens_days + 1)";
        $lastRenewable = "({$until} + certifications.renewable_days_after_expiry)";
        $notRevoked = 'certification_holdings.revoked_at IS NULL';
        $expires = 'certifications.validity_days IS NOT NULL';

        return match ($state) {
            CertificationState::Revoked => ['certification_holdings.revoked_at IS NOT NULL', []],
            CertificationState::Current => ["({$notRevoked} AND (certifications.validity_days IS NULL OR CAST(? AS date) < {$opens}))", [$today]],
            CertificationState::DueForRenewal => ["({$notRevoked} AND {$expires} AND CAST(? AS date) >= {$opens} AND CAST(? AS date) <= {$until})", [$today, $today]],
            CertificationState::Expired => ["({$notRevoked} AND {$expires} AND CAST(? AS date) > {$until} AND CAST(? AS date) <= {$lastRenewable})", [$today, $today]],
            CertificationState::Lapsed => ["({$notRevoked} AND {$expires} AND CAST(? AS date) > {$lastRenewable})", [$today]],
        };
    }

    /**
     * The holdings that count on a day, current or due for renewal (CERT-6), as an SQL condition for a
     * query that reads `certification_holdings` joined to `certifications`: the one condition the doors,
     * the lists of holders and the permissions a certification carries all read, made of {@see condition()}.
     *
     * @param  string  $today  The day asked about, `Y-m-d`.
     * @return array{0: literal-string, 1: list<string>} The condition and its bindings.
     */
    public function countingCondition(string $today): array
    {
        [$current, $currentBindings] = $this->condition(CertificationState::Current, $today);
        [$due, $dueBindings] = $this->condition(CertificationState::DueForRenewal, $today);

        return ["({$current} OR {$due})", [...$currentBindings, ...$dueBindings]];
    }

    /**
     * A day some days after another.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $days  How many days on; negative for before.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    private static function plus(string $day, int $days): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $day) {
            throw new \LogicException("{$day} is not a day written Y-m-d.");
        }

        return $date->modify(($days >= 0 ? '+' : '').$days.' days')->format('Y-m-d');
    }
}
