<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Metrics\MetricSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\Standing;
use App\Enums\Metrics\MetricUnit;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\Memberships\Plan;
use App\Models\Memberships\PlanGracePeriod;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Support\Metrics\MetricDefinition;
use App\Support\Metrics\MetricValue;
use Illuminate\Database\Eloquent\Builder;

/**
 * The memberships' metrics (docs/design.md REP-1, MEM-6, P6): how many people stand good now, and how
 * many are in their grace period, both counted in one pass and asked with `members.membership.list`.
 *
 * A person counts as the list of people kept to that standing would keep them: standing is decided for
 * each by the one answer to where people stand ({@see MembershipStandings}), and a merged record counts
 * for nobody. Only the people a membership could make good or in grace are read: the holder of a
 * membership of one person, and each person with a place today in a household a membership covers, where
 * that membership has a span paid to no earlier than today less the longest grace period any plan has
 * had, by the span's own day or a correction of it, or a span with no end, or an admin's extension of its
 * grace whose last day is today or later (PAY-26). Their standing is decided a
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

    /** How many people one batch reads. */
    private const int BATCH = 500;

    /**
     * The statements outside the batches: the longest grace periods, of the plans and their histories, and
     * whether the extensions of grace are kept yet, asked once.
     */
    private const int SETUP_STATEMENTS = 3;

    /**
     * The most statements one batch runs: reading its people, and deciding where they stand, which reads
     * their households, the memberships that cover them, those memberships' facts and the conditions
     * that hold a person at pending, and the suspensions, each once for the batch.
     */
    private const int BATCH_STATEMENTS = 20;

    /**
     * @param  MembershipStandings  $standings  Where each person stands.
     * @param  MembershipDays  $days  The organization's day.
     * @param  GraceExtensionsTable  $extensions  Whether the extensions of grace are kept yet.
     * @param  int  $ceiling  The most people one call reads.
     */
    public function __construct(
        private MembershipStandings $standings,
        private MembershipDays $days,
        private GraceExtensionsTable $extensions,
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
            new MetricDefinition(self::GOOD, 'Members in good standing', 'People whose standing is good now.', MetricUnit::Count, Permission::MembersMembershipList),
            new MetricDefinition(self::GRACE, 'Members in their grace period', 'People whose standing is in grace now: past the last day paid for, within their plan\'s grace period or an admin\'s extension of it.', MetricUnit::Count, Permission::MembersMembershipList),
        ];
    }

    /**
     * The most statements one reading runs: the longest grace periods, then a batch for each part of the
     * ceiling.
     */
    #[\Override]
    public function statements(): int
    {
        return self::SETUP_STATEMENTS + intdiv(max(1, $this->ceiling) + self::BATCH - 1, self::BATCH) * self::BATCH_STATEMENTS;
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
        $today = $this->days->dayOf($now);
        $candidates = $this->candidates($today);
        $counted = [Standing::Good->value => 0, Standing::Grace->value => 0];
        $read = 0;
        $lastKey = 0;
        $more = false;
        while ($read < $this->ceiling) {
            $chunk = min(self::BATCH, $this->ceiling - $read);
            /** @var list<Person> $rows */
            $rows = array_values((clone $candidates)->where('id', '>', $lastKey)->orderBy('id')->limit($chunk + 1)->get()->all());
            $more = count($rows) > $chunk;
            $people = array_slice($rows, 0, $chunk);
            if ($people === []) {
                break;
            }
            foreach ($this->standings->peopleAt($people, $now) as $standing) {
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

    /**
     * The people a membership could make good or in grace today, who are not merged into another.
     *
     * @param  string  $today  Today, `Y-m-d`.
     * @return Builder<Person>
     */
    private function candidates(string $today): Builder
    {
        $longest = max((int) Plan::query()->max('grace_period_seconds'), (int) PlanGracePeriod::query()->max('grace_period_seconds'));
        // A day more than the longest grace, so that no grace that ends part way through a day is missed.
        $earliest = \DateTimeImmutable::createFromFormat('!Y-m-d', $today, new \DateTimeZone('UTC'));
        if ($earliest === false) {
            throw new \LogicException('Today is not a day.');
        }
        $earliest = $earliest->modify('-'.(intdiv($longest + 86399, 86400) + 1).' days')->format('Y-m-d');
        $paidLateEnough = static function (Builder $periods) use ($earliest): void {
            $periods->whereNull('paid_through')->orWhere('paid_through', '>=', $earliest);
        };
        $extended = $this->extensions->isThere();
        $memberships = static fn (): Builder => Membership::query()
            ->where(static function (Builder $query) use ($paidLateEnough, $earliest, $extended, $today): void {
                $query->whereIn('id', MembershipPeriod::query()->select('membership_id')->where($paidLateEnough))
                    ->orWhereIn('id', MembershipPeriod::query()->select('membership_id')->whereIn('id', MembershipPeriodCorrection::query()->select('membership_period_id')->where('paid_through', '>=', $earliest)));
                if ($extended) {
                    // An extension may hold a membership in grace past every plan's grace.
                    $query->orWhereIn('id', GraceExtension::query()->select('membership_id')->where('until', '>=', $today));
                }
            });
        $holders = $memberships()->select('person_id')->whereNull('household_id');
        $households = $memberships()->select('household_id')->whereNotNull('household_id');
        $placed = HouseholdMember::query()->select('person_id')
            ->where('first_day', '<=', $today)
            ->where(static function (Builder $query) use ($today): void {
                $query->whereNull('last_day')->orWhere('last_day', '>=', $today);
            })
            ->whereIn('household_id', $households);

        return Person::query()->whereNull('merged_into_person_id')
            ->where(static function (Builder $query) use ($holders, $placed): void {
                $query->whereIn('id', $holders)->orWhereIn('id', $placed);
            });
    }
}
