<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Metrics\MetricSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\Standing;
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
 * {@see StandingCandidates::people()} gives them, the query the list reads too. Their standing is decided a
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
     * @param  MembershipStatuses  $standings  Where each person stands.
     * @param  StandingCandidates  $candidates  The people a membership could make good or in grace.
     * @param  int  $ceiling  The most people one call reads.
     */
    public function __construct(
        private MembershipStatuses $standings,
        private StandingCandidates $candidates,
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
        return self::SETUP_STATEMENTS + intdiv(max(1, $this->ceiling) + StandingCandidates::BATCH - 1, StandingCandidates::BATCH) * StandingCandidates::BATCH_STATEMENTS;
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
        $candidates = $this->candidates->people(Standing::Good, $now);
        $counted = [Standing::Good->value => 0, Standing::Grace->value => 0];
        $read = 0;
        $lastKey = 0;
        $more = false;
        while ($read < $this->ceiling) {
            $chunk = min(StandingCandidates::BATCH, $this->ceiling - $read);
            /** @var list<Person> $rows */
            $rows = array_values((clone $candidates)->where('id', '>', $lastKey)->orderBy('id')->limit($chunk + 1)->get()->all());
            $more = count($rows) > $chunk;
            $people = array_slice($rows, 0, $chunk);
            if ($people === []) {
                break;
            }
            foreach ($this->standings->getStatusesAt($people, $now) as $standing) {
                if ($standing !== null && isset($counted[$standing->value])) {
                    $counted[$standing->value]++;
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
            $standing = match ($key) {
                self::GOOD => Standing::Good,
                self::GRACE => Standing::Grace,
                default => null,
            };
            if ($standing !== null) {
                $values[] = new MetricValue($key, $counted[$standing->value], valueIsMore: $more);
            }
        }

        return $values;
    }
}
