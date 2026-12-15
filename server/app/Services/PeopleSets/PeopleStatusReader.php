<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Memberships\MembershipStatus;
use App\Models\People\Person;
use App\Support\Memberships\PersonStatus;
use Closure;
use Illuminate\Database\Eloquent\Collection;

/**
 * Where people stand, as the sets of people built on standing read it (docs/design.md MEM-6, P6): asked
 * of {@see MembershipStatuses}, the one answer to standing, and never worked out here. Listing everyone
 * of a standing reads the people a page at a time, each page's standing in a few reads.
 */
final readonly class PeopleStatusReader
{
    /** How many people one read of standing takes. */
    private const int PAGE = 500;

    /**
     * @param  MembershipStatuses  $statuses  Where people stand.
     */
    public function __construct(private MembershipStatuses $statuses) {}

    /**
     * Where a person stands at a moment.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function at(Person $person, \DateTimeImmutable $at): PersonStatus
    {
        return $this->statuses->getStatusAt($person, $at);
    }

    /**
     * Everyone who is not merged into another and whose standing now passes a test, oldest record first.
     *
     * @param  Closure(?MembershipStatus): bool  $in  Whether a standing is in; null for a person no membership covers.
     * @return list<Person>
     */
    public function everyoneNow(Closure $in): array
    {
        return $this->betweenNow(0, PHP_INT_MAX, $in);
    }

    /**
     * Everyone who is not merged into another and whose whole standing now passes a test, oldest record
     * first: for a set that reads more of a standing than its value, as the members sessions count do.
     *
     * @param  Closure(PersonStatus): bool  $in  Whether a person's standing is in.
     * @return list<Person>
     */
    public function listEveryoneByStatusNow(Closure $in): array
    {
        $found = [];
        Person::query()->whereNull('merged_into_person_id')->orderBy('id')->chunkById(self::PAGE, function (Collection $people) use (&$found, $in): void {
            /** @var list<Person> $page */
            $page = array_values($people->all());
            $statuses = $this->statuses->getPersonStatusesNow($page);
            foreach ($page as $person) {
                $status = $statuses[$person->id] ?? null;
                if ($status !== null && $in($status)) {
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
     * @param  Closure(?MembershipStatus): bool  $in  Whether a standing is in; null for a person no membership covers.
     * @return list<Person>
     */
    public function betweenNow(int $afterKey, int $throughKey, Closure $in): array
    {
        $found = [];
        Person::query()->whereNull('merged_into_person_id')->where('id', '>', $afterKey)->where('id', '<=', $throughKey)->orderBy('id')->chunkById(self::PAGE, function (Collection $people) use (&$found, $in): void {
            /** @var list<Person> $page */
            $page = array_values($people->all());
            $statuses = $this->statuses->getStatusesNow($page);
            foreach ($page as $person) {
                if ($in($statuses[$person->id] ?? null)) {
                    $found[] = $person;
                }
            }
        });

        return $found;
    }
}
