<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Metrics\MetricSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Metrics\MetricUnit;
use App\Models\People\Person;
use App\Support\Metrics\MetricDefinition;
use App\Support\Metrics\MetricValue;

/**
 * The memberships' metrics (docs/design.md REP-1, MEM-6, P6): how many people stand good now, and how
 * many are in their grace period, both counted in one pass and asked with `members.membership.view`.
 *
 * A person counts as the list of people kept to that standing would keep them: standing is decided for
 * each by the one answer to where people stand ({@see MembershipStatuses}), and a merged record counts
 * for nobody. Only the people a membership could make good or in grace are read, as
 * {@see StatusCandidates::people()} gives them, the query the list reads too. Their standing is decided a
 * batch at a time, and the counting stops at a ceiling: past it, both values say they are more.
 */
final readonly class MembershipMetrics implements MetricSource
{
    /** The metric of the people in good standing. */
    public const string GOOD = 'membersInGoodStanding';

    /** The metric of the people in their grace period. */
    public const string GRACE = 'membersInGrace';

    /** The most people one call reads, past which both values are more. */
    public const int CEILING = 10000;

    /** The statements outside the batches: whether the extensions of grace are kept yet, asked once. */
    private const int SETUP_STATEMENTS = 1;

    /**
     * @param  MembershipStatuses  $statuses  Where each person stands.
     * @param  StatusCandidates  $candidates  The people a membership could make good or in grace.
     * @param  int  $ceiling  The most people one call reads.
     */
    public function __construct(
        private MembershipStatuses $statuses,
        private StatusCandidates $candidates,
        private int $ceiling = self::CEILING,
    ) {}

    /**
     * The two metrics of standing.
     *
     * @return list<MetricDefinition>
     */
    #[\Override]
    public function metrics(): array
    {
        return [
            new MetricDefinition(self::GOOD, 'Members in good standing', 'People whose standing is good now.', MetricUnit::Count, Permission::MembersMembershipView),
            new MetricDefinition(self::GRACE, 'Members in their grace period', 'People whose standing is in grace now: past the last day paid for, within their plan\'s grace period or an admin\'s extension of it.', MetricUnit::Count, Permission::MembersMembershipView),
        ];
    }

    /**
     * The most statements one reading runs: the longest grace periods, then a batch for each part of the
     * ceiling.
     */
    #[\Override]
    public function statements(): int
    {
        return self::SETUP_STATEMENTS + intdiv(max(1, $this->ceiling) + StatusCandidates::BATCH - 1, StatusCandidates::BATCH) * StatusCandidates::BATCH_STATEMENTS;
    }

    /**
     * Count the people in good standing and in grace now, in one pass for both.
     *
     * @param  list<string>  $keys  The keys asked for.
     * @param  \DateTimeImmutable  $now  The moment.
     * @return list<MetricValue>
     */
    #[\Override]
    public function read(array $keys, \DateTimeImmutable $now): array
    {
        $candidates = $this->candidates->people(MembershipStatus::Good, $now);
        $counted = [MembershipStatus::Good->value => 0, MembershipStatus::Grace->value => 0];
        $read = 0;
        $lastKey = 0;
        $more = false;
        while ($read < $this->ceiling) {
            $chunk = min(StatusCandidates::BATCH, $this->ceiling - $read);
            /** @var list<Person> $rows */
            $rows = array_values((clone $candidates)->where('id', '>', $lastKey)->orderBy('id')->limit($chunk + 1)->get()->all());
            $more = count($rows) > $chunk;
            $people = array_slice($rows, 0, $chunk);
            if ($people === []) {
                break;
            }
            foreach ($this->statuses->getStatusesAt($people, $now) as $status) {
                if ($status !== null && isset($counted[$status->value])) {
                    $counted[$status->value]++;
                }
            }
            $read += count($people);
            $lastKey = $people[count($people) - 1]->id;
            if (! $more) {
                break;
            }
        }
        $values = [];
        foreach ($keys as $key) {
            $status = match ($key) {
                self::GOOD => MembershipStatus::Good,
                self::GRACE => MembershipStatus::Grace,
                default => null,
            };
            if ($status !== null) {
                $values[] = new MetricValue($key, $counted[$status->value], valueIsMore: $more);
            }
        }

        return $values;
    }
}
