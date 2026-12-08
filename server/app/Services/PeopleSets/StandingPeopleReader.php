<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Memberships\Standing;
use App\Models\People\Person;
use App\Support\Memberships\PersonStanding;
use Closure;
use Illuminate\Database\Eloquent\Collection;

/**
 * Where people stand, as the sets of people built on standing read it (docs/design.md MEM-6, P6): asked
 * of {@see MembershipStandings}, the one answer to standing, and never worked out here. Listing everyone
 * of a standing reads the people a page at a time, each page's standing in a few reads.
 */
final readonly class StandingPeopleReader
{
    /** How many people one read of standing takes. */
    private const int PAGE = 500;

    /**
     * @param  MembershipStandings  $standings  Where people stand.
     */
    public function __construct(private MembershipStandings $standings) {}

    /**
     * Where a person stands at a moment.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function at(Person $person, \DateTimeImmutable $at): PersonStanding
    {
        return $this->standings->personAt($person, $at);
    }

    /**
     * Everyone who is not merged into another and whose standing now passes a test, oldest record first.
     *
     * @param  Closure(?Standing): bool  $in  Whether a standing is in; null for a person no membership covers.
     * @return list<Person>
     */
    public function everyoneNow(Closure $in): array
    {
        return $this->betweenNow(0, PHP_INT_MAX, $in);
    }

    /**
     * Everyone who is not merged into another and whose whole standing now passes a test, oldest record
     * first: for a set that reads more of a standing than its value, as the members events count do.
     *
     * @param  Closure(PersonStanding): bool  $in  Whether a person's standing is in.
     * @return list<Person>
     */
    public function everyoneStandingNow(Closure $in): array
    {
        $found = [];
        Person::query()->whereNull('merged_into_person_id')->orderBy('id')->chunkById(self::PAGE, function (Collection $people) use (&$found, $in): void {
            /** @var list<Person> $page */
            $page = array_values($people->all());
            $standings = $this->standings->peopleStandingsNow($page);
            foreach ($page as $person) {
                $standing = $standings[$person->id] ?? null;
                if ($standing !== null && $in($standing)) {
                    $found[] = $person;
                }
            }
        });

        return $found;
    }

    /**
     * Everyone whose row key is after one key and up to another, who is not merged into another and whose
     * standing now passes a test, oldest record first.
     *
     * @param  int  $afterKey  The row key to start after.
     * @param  int  $throughKey  The last row key to take.
     * @param  Closure(?Standing): bool  $in  Whether a standing is in; null for a person no membership covers.
     * @return list<Person>
     */
    public function betweenNow(int $afterKey, int $throughKey, Closure $in): array
    {
        $found = [];
        Person::query()->whereNull('merged_into_person_id')->where('id', '>', $afterKey)->where('id', '<=', $throughKey)->orderBy('id')->chunkById(self::PAGE, function (Collection $people) use (&$found, $in): void {
            /** @var list<Person> $page */
            $page = array_values($people->all());
            $standings = $this->standings->peopleNow($page);
            foreach ($page as $person) {
                if ($in($standings[$person->id] ?? null)) {
                    $found[] = $person;
                }
            }
        });

        return $found;
    }
}
