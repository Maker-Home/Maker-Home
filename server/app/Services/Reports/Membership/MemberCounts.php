<?php

declare(strict_types=1);

namespace App\Services\Reports\Membership;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Memberships\Standing;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\PersonStanding;
use App\Support\Reports\MemberTally;
use Carbon\CarbonImmutable;

/**
 * The one place the reports count members (docs/design.md REP-4, REP-1, MEM-6): who is a member at a
 * moment, and who joined and who departed between two moments, so that the board summary and every report
 * of membership give the same figures for the same moments. A member is a person on file, not merged into
 * another, whose standing is good or grace, as the one decider of standing gives it
 * ({@see MembershipStandings}). A join is a person who was not a member at one moment and is at the next;
 * a departure is one who was and is not. A person who joined and departed between the two is in neither
 * count, so the members at the first moment, with the joins and less the departures, are the members at
 * the second.
 *
 * Every person is read a batch at a time, and each batch's standings once at each moment asked, so what a
 * count costs grows with the batches and the moments and never with each person's history. Nothing is
 * stored.
 */
final readonly class MemberCounts
{
    /** How many people are read together. */
    private const int BATCH = 500;

    /**
     * @param  MembershipStandings  $standings  Where each person stood at a moment.
     * @param  MembershipDays  $days  The moment a day ends at.
     */
    public function __construct(
        private MembershipStandings $standings,
        private MembershipDays $days,
    ) {}

    /**
     * The members at each of some moments, with the joins and the departures between each and the next.
     * Where a caller reads more of the members, it is handed, for each batch, the standing of each of its
     * members at each moment, by the moments' order and then the people's row keys, and the batch's people
     * as they were read, so it reads none of them again.
     *
     * @param  list<\DateTimeImmutable>  $moments  The moments, the earliest first.
     * @param  ?\Closure(list<array<int, PersonStanding>>, array<int, Person>): void  $members  Given each batch's members, and the batch's people by row key; null where no more is read.
     */
    public function at(array $moments, ?\Closure $members = null): MemberTally
    {
        $counts = array_fill(0, count($moments), 0);
        $gaps = max(0, count($moments) - 1);
        $joins = array_fill(0, $gaps, 0);
        $departures = array_fill(0, $gaps, 0);
        $people = Person::query()->whereNull('merged_into_person_id')->orderBy('id');
        foreach ($people->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Person> $batch */
            $batch = array_values($chunk->all());
            $atMoments = array_map(fn (\DateTimeImmutable $moment): array => $this->standings->peopleStandingsAt($batch, $moment), $moments);
            $membersAt = array_fill(0, count($moments), []);
            foreach ($batch as $person) {
                $was = null;
                foreach ($atMoments as $index => $standings) {
                    $standing = $standings[$person->id] ?? null;
                    $is = self::isMember($standing);
                    if ($is && $standing !== null) {
                        $counts[$index]++;
                        $membersAt[$index][$person->id] = $standing;
                    }
                    if ($was !== null) {
                        $joins[$index - 1] += ! $was && $is ? 1 : 0;
                        $departures[$index - 1] += $was && ! $is ? 1 : 0;
                    }
                    $was = $is;
                }
            }
            if ($members !== null) {
                $byKey = [];
                foreach ($batch as $person) {
                    $byKey[$person->id] = $person;
                }
                $members($membersAt, $byKey);
            }
        }

        return new MemberTally(array_values($counts), array_values($joins), array_values($departures));
    }

    /**
     * The moment a period that starts on a day starts at: the end of the day before it.
     *
     * @param  string  $day  The period's first day, `Y-m-d`.
     */
    public function startOf(string $day): \DateTimeImmutable
    {
        return $this->days->momentOf(CarbonImmutable::parse($day)->subDay()->format('Y-m-d'));
    }

    /**
     * Whether a standing is a member's: good standing or grace.
     *
     * @param  ?PersonStanding  $standing  The standing; null for none.
     */
    public static function isMember(?PersonStanding $standing): bool
    {
        return in_array($standing?->standing, [Standing::Good, Standing::Grace], true);
    }
}
