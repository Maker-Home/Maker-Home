<?php

declare(strict_types=1);

namespace App\Services\Queues\Facts;

use App\Contracts\People\PersonAges;
use App\Contracts\Queues\QueueReader;
use App\Enums\Queues\QueueRecordKind;
use App\Models\People\Guardianship;
use App\Models\People\Person;
use App\Services\Audit\AuditReader;
use App\Support\Queues\QueueFact;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * The items of the guardian missing queue (docs/design.md QUE-3, AGE-8): each person on record who is
 * under 18 by a recorded date of birth and has no guardian on record. A person leaves the queue when a
 * guardian is added, when they turn 18, and when they are merged into another record. A person with no
 * date of birth is not assumed to be young. The fact is taken to hold since the person was recorded, or
 * since they last lost a guardian, as the audit trail records the guardianship's removal: so a person
 * whose guardian is added and then removed comes back as a new item, and a take made before it ended
 * when the item left (QUE-2).
 */
final readonly class GuardianMissing implements QueueReader
{
    /**
     * @param  PersonAges  $ages  Says who is under 18 today.
     * @param  AuditReader  $trail  When a person last lost a guardian.
     */
    public function __construct(private PersonAges $ages, private AuditReader $trail) {}

    /**
     * Every person under 18 with no guardian on record.
     *
     * @return list<QueueFact>
     *
     * @throws \JsonException When the trail cannot be asked.
     */
    #[\Override]
    public function items(): array
    {
        $eighteenYearsAgo = CarbonImmutable::instance($this->ages->today())->subYears(18)->format('Y-m-d');
        $people = Person::query()
            ->whereNull('merged_into_person_id')
            ->whereNotNull('date_of_birth')
            ->where('date_of_birth', '>', $eighteenYearsAgo)
            ->whereNotExists(static function (Builder $guardians): void {
                $guardians->selectRaw('1')->from('guardianships')->whereColumn('guardianships.person_id', 'people.id');
            })
            ->orderBy('id')->get();
        $items = [];
        $guardianship = (new Guardianship)->auditRecordKind();
        foreach ($people as $person) {
            if ($this->ages->isKnownUnder18($person)) {
                $since = $person->created_at;
                $lostGuardian = $this->trail->lastRemovalReferring($guardianship, 'personId', $person->public_id);
                if ($lostGuardian !== null && $lostGuardian->greaterThan($since)) {
                    $since = $lostGuardian;
                }
                $items[] = new QueueFact(QueueRecordKind::Person, $person->publicId(), $person, $since->toDateTimeImmutable());
            }
        }

        return $items;
    }
}
