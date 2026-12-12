<?php

declare(strict_types=1);

namespace App\Services\BillingSwitch;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Support\BillingSwitch\SourceRollEntry;
use App\Support\PublicId;
use App\Support\Tasks\SourceRollWriteDetails;
use App\Support\Tasks\TaskDetails;
use Illuminate\Database\Eloquent\Builder;

/**
 * The tasks of the list Out of step with the source (docs/design.md MIG-42, QUE-2, QUE-3): each person a
 * membership this system bills covers whose record at the import source, as its last run brought it,
 * shows otherwise than {@see SourceRoll} decides it should. The doors there open person by person, so a
 * household gives an item for each of its people out of step. An item is the person, and says which
 * membership covers them and what the source should show. It leaves when the source agrees, by a run
 * that brings the record as it should be or by a change here, and when the source bills the membership
 * again. Each item says too what the hourly write of the roll last did for its person.
 *
 * Every read costs the same however many memberships this system bills: they are read in one statement
 * and the roll is asked once for them all. It reads and never writes.
 */
final readonly class SourceOutOfStepTaskList implements TaskListReader
{
    /**
     * @param  SourceRoll  $roll  What the source should show of each person, and whether it shows otherwise.
     * @param  HouseholdRepository  $households  The household a person has a place in now.
     * @param  SourceRollWriteLog  $writes  What the hourly write of the roll last did for each person.
     */
    public function __construct(private SourceRoll $roll, private HouseholdRepository $households, private SourceRollWriteLog $writes) {}

    /**
     * Every person out of step.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->getDetails(array_values(Membership::query()->where('billed_by', MembershipBiller::Here->value)->orderBy('id')->get()->all()), null);
    }

    /**
     * How many people are out of step.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->list());
    }

    /**
     * One person, while they are out of step: the memberships billed here that may cover them are read,
     * their own and their household's.
     *
     * @param  PublicId  $recordId  The person's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        $person = Person::query()->where('public_id', $recordId->value)->whereNull('merged_into_person_id')->first();
        if ($person === null) {
            return null;
        }
        $householdId = $this->households->findMember($person)?->household_id;
        $memberships = Membership::query()->where('billed_by', MembershipBiller::Here->value)
            ->where(static function (Builder $query) use ($person, $householdId): void {
                $query->where(static fn (Builder $own): Builder => $own->where('person_id', $person->id)->whereNull('household_id'));
                if ($householdId !== null) {
                    $query->orWhere('household_id', $householdId);
                }
            })->orderBy('id')->get()->all();

        return $this->getDetails(array_values($memberships), $person->id)[0] ?? null;
    }

    /**
     * The items of the people some memberships cover who are out of step, each person once.
     *
     * @param  list<Membership>  $memberships  The memberships, billed here.
     * @param  ?int  $personKey  The one person asked about; null for everyone.
     * @return list<TaskDetails>
     */
    private function getDetails(array $memberships, ?int $personKey): array
    {
        $entries = [];
        foreach ($this->roll->of($memberships) as $entry) {
            if ($entry->outOfStep && ($personKey === null || $entry->person->id === $personKey)) {
                $entries[$entry->person->id] ??= $entry;
            }
        }
        $last = $this->writes->lastOf(array_keys($entries));

        return array_values(array_map(static fn (SourceRollEntry $entry): TaskDetails => self::getTaskDetails($entry, $last[$entry->person->id] ?? null), $entries));
    }

    /**
     * The item of one person out of step.
     *
     * @param  SourceRollEntry  $entry  Where they stand against the roll.
     * @param  ?SourceRollWriteDetails  $lastWrite  What the hourly write of the roll last did for them; null for nothing.
     */
    private static function getTaskDetails(SourceRollEntry $entry, ?SourceRollWriteDetails $lastWrite): TaskDetails
    {
        return new TaskDetails(TaskRecordType::Person, $entry->person->publicId(), $entry->person, $entry->since, sourceRoll: $entry->details->withLastWrite($lastWrite));
    }
}
