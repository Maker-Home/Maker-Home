<?php

declare(strict_types=1);

namespace App\Services\Queues\Facts;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\PersonAges;
use App\Contracts\Queues\QueueReader;
use App\Enums\Memberships\Standing;
use App\Enums\Queues\QueueRecordKind;
use App\Models\People\Guardianship;
use App\Models\People\Person;
use App\Services\Audit\AuditReader;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * The items of the guardian missing queue (docs/design.md QUE-3, AGE-8, AGE-9): each member under 18 by
 * a recorded date of birth who has no guardian on record. A member is a person a membership covers now,
 * as holder or through a household, that has not ended, whatever its standing, as the memberships part
 * answers it: a young person on record who is no member, or whose membership has ended, is not listed
 * (a child who comes to an event is caught by the waivers it needs). A person leaves the queue when a
 * guardian is added, when they turn 18, when their membership ends, and when they are merged into
 * another record. A person with no date of birth is not assumed to be young. The fact is taken to hold
 * since the person was recorded, or since they last lost a guardian, as the audit trail records the
 * guardianship's removal.
 */
final readonly class GuardianMissing implements QueueReader
{
    /**
     * @param  PersonAges  $ages  Says who is under 18 today.
     * @param  AuditReader  $trail  When a person last lost a guardian.
     * @param  MembershipStandings  $standings  Says who is a member now.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private PersonAges $ages,
        private AuditReader $trail,
        private MembershipStandings $standings,
        private ClockInterface $clock,
    ) {}

    /**
     * Every member under 18 with no guardian on record.
     *
     * @return list<QueueFact>
     *
     * @throws \JsonException When the trail cannot be asked.
     */
    #[\Override]
    public function items(): array
    {
        return $this->factsOf(array_values($this->young()->orderBy('id')->get()->all()));
    }

    /**
     * How many members under 18 have no guardian on record.
     *
     * @throws \JsonException When the trail cannot be asked.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->items());
    }

    /**
     * One person, while they are a member under 18 with no guardian on record.
     *
     * @param  PublicId  $recordId  The person's id.
     *
     * @throws \JsonException When the trail cannot be asked.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        return $this->factsOf(array_values($this->young()->where('public_id', $recordId->value)->get()->all()))[0] ?? null;
    }

    /**
     * The unmerged people under 18 by their date of birth with no guardian on record.
     *
     * @return Builder<Person>
     */
    private function young(): Builder
    {
        $eighteenYearsAgo = CarbonImmutable::instance($this->ages->today())->subYears(18)->format('Y-m-d');

        return Person::query()
            ->whereNull('merged_into_person_id')
            ->whereNotNull('date_of_birth')
            ->where('date_of_birth', '>', $eighteenYearsAgo)
            ->whereNotExists(static function (QueryBuilder $guardians): void {
                $guardians->selectRaw('1')->from('guardianships')->whereColumn('guardianships.person_id', 'people.id');
            });
    }

    /**
     * The items of those of some young people who are members under 18.
     *
     * @param  list<Person>  $people  The people.
     * @return list<QueueFact>
     *
     * @throws \JsonException When the trail cannot be asked.
     */
    private function factsOf(array $people): array
    {
        $items = [];
        $guardianship = (new Guardianship)->auditRecordKind();
        foreach ($people as $person) {
            if (! $this->ages->isKnownUnder18($person) || ! $this->isMember($person)) {
                continue;
            }
            $since = $person->created_at;
            $lostGuardian = $this->trail->lastRemovalReferring($guardianship, 'personId', $person->public_id);
            if ($lostGuardian !== null && $lostGuardian->greaterThan($since)) {
                $since = $lostGuardian;
            }
            $items[] = new QueueFact(QueueRecordKind::Person, $person->publicId(), $person, $since->toDateTimeImmutable());
        }

        return $items;
    }

    /**
     * Whether a membership that has not ended covers the person now.
     *
     * @param  Person  $person  The person.
     */
    private function isMember(Person $person): bool
    {
        $membership = $this->standings->personNow($person)->membership;

        return $membership !== null && $this->standings->membershipAt($membership, $this->clock->now()) !== Standing::Ended;
    }
}
