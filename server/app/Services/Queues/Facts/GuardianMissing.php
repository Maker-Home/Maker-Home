<?php

declare(strict_types=1);

namespace App\Services\Queues\Facts;

use App\Contracts\People\PersonAges;
use App\Contracts\Queues\QueueReader;
use App\Enums\Queues\QueueRecordKind;
use App\Models\People\Person;
use App\Support\Queues\QueueFact;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * The items of the guardian missing queue (docs/design.md QUE-3, AGE-8): each person on record who is
 * under 18 by a recorded date of birth and has no guardian on record. A person leaves the queue when a
 * guardian is added, when they turn 18, and when they are merged into another record. A person with no
 * date of birth is not assumed to be young. The fact is taken to hold since the person was recorded.
 */
final readonly class GuardianMissing implements QueueReader
{
    /**
     * @param  PersonAges  $ages  Says who is under 18 today.
     */
    public function __construct(private PersonAges $ages) {}

    /**
     * Every person under 18 with no guardian on record.
     *
     * @return list<QueueFact>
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
        foreach ($people as $person) {
            if ($this->ages->isKnownUnder18($person)) {
                $items[] = new QueueFact(QueueRecordKind::Person, $person->publicId(), $person, $person->created_at->toDateTimeImmutable());
            }
        }

        return $items;
    }
}
