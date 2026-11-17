<?php

declare(strict_types=1);

namespace App\Services\Queues\Facts;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Queues\QueueReader;
use App\Enums\Memberships\Standing;
use App\Enums\Queues\QueueRecordType;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipFacts;
use App\Support\PublicId;
use App\Support\Queues\HeldCount;
use App\Support\Queues\QueueFact;

/**
 * The items of the Leaving queue (docs/design.md MEM-19, QUE-2, QUE-3): each person whose membership
 * lapsed or ended, whom no membership covers now, and who still holds something of the organization's, as
 * each part that keeps such things reports it through {@see LeavingSources}. An item counts what is held
 * by type, so a person reads as two units and one registration. A person leaves the queue when nothing is
 * held, when a membership covers them again or one of theirs is pending to begin, and when they are merged
 * into another record. A person no membership ever covered is no item, whatever they hold.
 *
 * Who is leaving is read from the memberships part's standing now: the membership a person's standing
 * comes from, the best of those that cover them, stands lapsed or ended. A suspended person is asked
 * about that membership's own standing, since a suspension says nothing of whether it covers them.
 *
 * The fact is taken to hold since the later of: the day that membership last stopped standing good or in
 * grace, and the moment the oldest thing held now was taken or made. So a person who gave everything back
 * and then took something again is a new item, and a take made before is not carried over (R105).
 *
 * Every read costs the same however many people hold something: each source is asked once for them all,
 * and the people, their standings and their memberships' facts are each read once.
 */
final readonly class Leaving implements QueueReader
{
    /**
     * @param  LeavingSources  $sources  What each part reports as held.
     * @param  MembershipStandings  $standings  Who no membership covers now, and since when.
     * @param  MembershipDays  $days  Today, and the moment a day begins.
     */
    public function __construct(
        private LeavingSources $sources,
        private MembershipStandings $standings,
        private MembershipDays $days,
    ) {}

    /**
     * Every person leaving who still holds something.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        $held = $this->heldBy(null);
        if ($held === []) {
            return [];
        }

        return $this->factsOf(array_values(Person::query()->whereIn('id', array_keys($held))->whereNull('merged_into_person_id')->orderBy('id')->get()->all()), $held);
    }

    /**
     * How many people are leaving and still hold something.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->items());
    }

    /**
     * One person, while they are leaving and still hold something.
     *
     * @param  PublicId  $recordId  The person's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        $person = Person::query()->where('public_id', $recordId->value)->whereNull('merged_into_person_id')->first();
        if ($person === null) {
            return null;
        }
        $held = $this->heldBy([$person->id]);

        return $held === [] ? null : ($this->factsOf([$person], $held)[0] ?? null);
    }

    /**
     * What each source reports as held, by person.
     *
     * @param  ?list<int>  $personKeys  The people's row keys; null for everyone.
     * @return array<int, non-empty-list<HeldCount>> By the people's row keys, in the order of the types.
     */
    private function heldBy(?array $personKeys): array
    {
        $held = [];
        foreach ($this->sources->sources() as $source) {
            foreach ($source->heldBy($personKeys) as $personKey => $count) {
                $held[$personKey][] = $count;
            }
        }

        return $held;
    }

    /**
     * The items of those of some people who hold something and whom no membership covers now.
     *
     * @param  list<Person>  $people  The people.
     * @param  array<int, non-empty-list<HeldCount>>  $held  What each holds, by row key.
     * @return list<QueueFact>
     */
    private function factsOf(array $people, array $held): array
    {
        $now = $this->days->now();
        $standings = $this->standings->peopleStandingsNow($people);
        $suspendedMemberships = [];
        foreach ($people as $person) {
            $standing = $standings[$person->id] ?? null;
            if ($standing?->standing === Standing::Suspended && $standing->membership !== null) {
                $suspendedMemberships[$standing->membership->id] = $standing->membership;
            }
        }
        $own = $this->standings->ownStandingsAt(array_values($suspendedMemberships), $now);
        /** @var array<int, Membership> $leaving By the people's row keys. */
        $leaving = [];
        foreach ($people as $person) {
            $standing = $standings[$person->id] ?? null;
            $membership = $standing?->membership;
            if ($membership === null) {
                continue;
            }
            $stands = $standing->standing === Standing::Suspended ? ($own[$membership->id] ?? null) : $standing->standing;
            if ($stands === Standing::Lapsed || $stands === Standing::Ended) {
                $leaving[$person->id] = $membership;
            }
        }
        $memberships = [];
        foreach ($leaving as $membership) {
            $memberships[$membership->id] = $membership;
        }
        $facts = $this->standings->factsOf(array_values($memberships));
        $items = [];
        foreach ($people as $person) {
            $membership = $leaving[$person->id] ?? null;
            if ($membership === null) {
                continue;
            }
            $oldest = min(array_map(static fn (HeldCount $count): \DateTimeImmutable => $count->since, $held[$person->id]));
            $since = max($this->coverEndedAt($facts[$membership->id], $membership), $oldest);
            $items[] = new QueueFact(QueueRecordType::Person, $person->publicId(), $person, $since, held: $held[$person->id]);
        }

        return $items;
    }

    /**
     * When a membership last stopped covering: the first moment of the last day on which it stood neither
     * good nor in grace after a day on which it did, up to today. Its standing changes only on its
     * boundary days, so those alone are asked. A membership that never covered anyone stopped when it was
     * recorded.
     *
     * @param  MembershipFacts  $facts  The membership's facts.
     * @param  Membership  $membership  The membership.
     */
    private function coverEndedAt(MembershipFacts $facts, Membership $membership): \DateTimeImmutable
    {
        $today = $this->days->today();
        $covered = false;
        $stopped = null;
        foreach ($facts->boundaryDays() as $day) {
            if ($day > $today) {
                break;
            }
            $covers = $facts->standingOn($day, false)->isMember();
            if ($covered && ! $covers) {
                $stopped = $day;
            }
            $covered = $covers;
        }
        if ($stopped === null) {
            return $membership->created_at->toDateTimeImmutable();
        }

        return $this->days->momentOf(MembershipFacts::addDays($stopped, -1))->modify('+1 microsecond');
    }
}
