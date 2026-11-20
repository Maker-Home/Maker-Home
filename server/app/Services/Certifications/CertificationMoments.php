<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Certifications\CertificationState;
use App\Enums\WorkingTable;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Services\Audit\WorkingStore;
use App\Services\Memberships\MembershipDays;
use App\Support\Certifications\CertificationStanding;
use App\Support\Memberships\MembershipFacts;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * The moments of a certification's period that its holder is told of (docs/design.md CERT-8, D150, P6,
 * MIG-23), each announced once for a period:
 *
 * - renewal opens: `certification.expiring`, from the first day it may be renewed;
 * - it ends soon: `certification.expiring` again, from 14 days before the end, the period's last day
 *   being the 14th; where renewal opens later than that, the two are one moment, announced once;
 * - it expired: `certification.expired`, from the day after its last day, while it can still be renewed.
 *
 * Where a holding stands is worked out by {@see CertificationStandings} from its last grant and the
 * certification's figures, and the holdings due for renewal or expired today are found by that class's
 * own condition. A run announces the moment a holding is at on the day it runs, so a run after a missed
 * day still announces the moment that is current, and one passed over is not announced late. A revoked
 * holding, one that never expires, one that lapsed and one of a deleted certification are told nothing.
 *
 * History is history: a moment whose day came before the day its period's grant was recorded here is
 * never announced, so a holding an import brings already due or expired tells nobody of what had passed.
 *
 * Which moment of which period was announced is working state, kept in `certification_announcements`:
 * the claim names the grant that gave the period, the moment and the period's last day, and is written in
 * the transaction that announces the hook, so a run tried again, two runs at once and a run by hand
 * announce each once. A renewal is a new grant, and its period has moments of its own.
 */
final readonly class CertificationMoments
{
    /** The moment renewal opens. */
    public const string RENEWAL_OPENS = 'renewalOpens';

    /** The moment 14 days before the end. */
    public const string ENDS_SOON = 'endsSoon';

    /** The moment after the end, while it can still be renewed. */
    public const string EXPIRED = 'expired';

    /** How many days before the end, the last day counted, the holder is told it ends soon. */
    public const int ENDS_SOON_DAYS = 14;

    /** How many holdings a run reads at once. */
    private const int CHUNK = 200;

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each moment is announced in. Its default connection is asked at each call.
     * @param  CertificationHoldings  $holdings  The last grants and where each holding stands.
     * @param  CertificationStandings  $standings  Which holdings are due or expired on a day.
     * @param  WorkingStore  $store  The claims.
     * @param  HookAnnouncer  $hooks  Announces each moment.
     * @param  MembershipDays  $days  The organization's today, and the day a grant was recorded.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CertificationHoldings $holdings,
        private CertificationStandings $standings,
        private WorkingStore $store,
        private HookAnnouncer $hooks,
        private MembershipDays $days,
    ) {}

    /**
     * Announce the moment every holding is at today, each once.
     *
     * @return int How many were announced in this run.
     */
    public function announce(): int
    {
        $today = $this->days->today();
        [$due, $dueBindings] = $this->standings->condition(CertificationState::DueForRenewal, $today);
        [$expired, $expiredBindings] = $this->standings->condition(CertificationState::Expired, $today);
        $announced = 0;
        CertificationHolding::query()
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->whereNull('certifications.retired_at')
            ->whereRaw("({$due} OR {$expired})", [...$dueBindings, ...$expiredBindings])
            ->select('certification_holdings.*')
            ->chunkById(self::CHUNK, function (Collection $chunk) use ($today, &$announced): void {
                /** @var list<CertificationHolding> $holdings */
                $holdings = array_values($chunk->all());
                (new CertificationHolding)->newCollection($holdings)->load(['person', 'certification']);
                $last = $this->holdings->lastGrants($holdings);
                foreach ($holdings as $holding) {
                    $grant = $last[$holding->id] ?? throw new \LogicException('A holding has a grant.');
                    $standing = $this->holdings->standingOf($holding, $holding->certification, $grant, $today);
                    $moment = self::momentOn($standing, $today);
                    if ($moment === null || $moment['day'] < $this->days->dayOf($grant->created_at)) {
                        continue;
                    }
                    if ($this->announceOnce($holding, $grant, $standing, $moment['moment'])) {
                        $announced++;
                    }
                }
            }, 'certification_holdings.id', 'id');

        return $announced;
    }

    /**
     * The moment a holding that stands so is at on a day, with the day that moment began; null for none.
     *
     * @param  CertificationStanding  $standing  Where it stands that day.
     * @param  string  $today  The day, `Y-m-d`.
     * @return ?array{moment: string, day: string}
     */
    public static function momentOn(CertificationStanding $standing, string $today): ?array
    {
        if ($standing->validUntil === null || $standing->renewableFrom === null) {
            return null;
        }
        $endsSoon = max($standing->renewableFrom, MembershipFacts::addDays($standing->validUntil, 1 - self::ENDS_SOON_DAYS));

        return match ($standing->state) {
            CertificationState::DueForRenewal => $today >= $endsSoon ? ['moment' => self::ENDS_SOON, 'day' => $endsSoon] : ['moment' => self::RENEWAL_OPENS, 'day' => $standing->renewableFrom],
            CertificationState::Expired => ['moment' => self::EXPIRED, 'day' => MembershipFacts::addDays($standing->validUntil, 1)],
            default => null,
        };
    }

    /**
     * Claim a moment of a period and announce it, once.
     *
     * @param  CertificationHolding  $holding  The holding, its person and certification read.
     * @param  CertificationGrant  $grant  The grant that gave the period.
     * @param  CertificationStanding  $standing  Where the holding stands today.
     * @param  string  $moment  The moment.
     * @return bool Whether it was announced now; false where it was before.
     *
     * @throws \LogicException When the standing has no last day, which a holding that is due or expired has.
     */
    private function announceOnce(CertificationHolding $holding, CertificationGrant $grant, CertificationStanding $standing, string $moment): bool
    {
        $validUntil = $standing->validUntil ?? throw new \LogicException('A holding due or expired has a last day.');

        return $this->connections->connection()->transaction(function () use ($holding, $grant, $standing, $moment, $validUntil): bool {
            $claimed = $this->store->statement(
                WorkingTable::CertificationAnnouncements,
                'INSERT INTO certification_announcements (certification_grant_id, moment, valid_until, announced_at) VALUES (?, ?, ?, ?::timestamptz) ON CONFLICT DO NOTHING',
                [$grant->id, $moment, $validUntil, CarbonImmutable::instance($this->days->now())->utc()->format(self::MOMENT_FORMAT)],
            );
            if ($claimed !== 1) {
                return false;
            }
            $about = [
                'personId' => $holding->person->public_id,
                'certificationId' => $holding->certification->public_id,
                'certificationHoldingId' => $holding->public_id,
                'certificationGrantId' => $grant->public_id,
                'validUntil' => $validUntil,
            ];
            if ($moment === self::EXPIRED) {
                $this->hooks->announce(HookName::CertificationExpired, [...$about, 'renewableUntil' => $standing->renewableUntil]);
            } else {
                $this->hooks->announce(HookName::CertificationExpiring, $about);
            }

            return true;
        });
    }
}
