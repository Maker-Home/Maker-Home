<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\Households;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Household;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Support\Audit\RecordGone;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * Households (docs/design.md MEM-2): the one place one is made or its people change. The payer is
 * always one of its people; a person is in at most one household, which the database holds too.
 *
 * Every change decides inside its transaction, from what is stored, never from the models it was
 * handed: it reads the person's row under a lock first (so a person merged into another is not written
 * about, {@see RecordGone}, and two changes of one person take turns), then, for a change that touches
 * who pays, the household's row `FOR UPDATE`, so taking the payer out and naming a new one cannot cross.
 * People are locked before the household, the order a merge takes them in.
 */
final readonly class HouseholdService implements Households
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  StandingPeople  $standing  Checks the person still stands, under a lock.
     */
    public function __construct(
        private ConnectionInterface $database,
        private StandingPeople $standing,
    ) {}

    /**
     * Make a household of one.
     *
     * @param  Person  $payer  Who pays.
     *
     * @throws RecordGone When the payer was merged into another person.
     */
    #[\Override]
    public function create(Person $payer): Household|Refusal
    {
        return $this->database->transaction(function () use ($payer): Household|Refusal {
            $this->standing->hold($payer);
            if ($this->membership($payer) !== null) {
                return $this->inAnother();
            }
            $household = new Household(['payer_person_id' => $payer->id]);
            $household->save();
            (new HouseholdMember(['household_id' => $household->id, 'person_id' => $payer->id]))->save();

            return $household;
        });
    }

    /**
     * Add a person.
     *
     * @param  Household  $household  The household.
     * @param  Person  $person  The person.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function add(Household $household, Person $person): true|Refusal
    {
        return $this->database->transaction(function () use ($household, $person): true|Refusal {
            $this->standing->hold($person);
            $membership = $this->membership($person);
            if ($membership !== null) {
                return $membership->household_id === $household->id ? true : $this->inAnother();
            }
            (new HouseholdMember(['household_id' => $household->id, 'person_id' => $person->id]))->save();

            return true;
        });
    }

    /**
     * Take a person out.
     *
     * @param  Household  $household  The household.
     * @param  Person  $person  The person.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function remove(Household $household, Person $person): true|Refusal
    {
        return $this->database->transaction(function () use ($household, $person): true|Refusal {
            $this->standing->hold($person);
            $stored = $this->locked($household);
            $membership = $this->membership($person);
            if ($membership === null || $membership->household_id !== $stored->id) {
                return $this->notIn();
            }
            if ($stored->payer_person_id === $person->id) {
                return new Refusal(RefusalCode::StillDependedOn, 'The payer stays in the household until someone else pays for it.', 'The payer of a household is replaced before they leave it.');
            }
            $membership->delete();

            return true;
        });
    }

    /**
     * Make another of its people the payer.
     *
     * @param  Household  $household  The household; its payer is updated on the model too.
     * @param  Person  $payer  The new payer.
     *
     * @throws RecordGone When the new payer was merged into another person.
     */
    #[\Override]
    public function changePayer(Household $household, Person $payer): true|Refusal
    {
        return $this->database->transaction(function () use ($household, $payer): true|Refusal {
            $this->standing->hold($payer);
            $stored = $this->locked($household);
            $membership = $this->membership($payer);
            if ($membership === null || $membership->household_id !== $stored->id) {
                return $this->notIn();
            }
            $stored->payer_person_id = $payer->id;
            $stored->save();
            $household->setRawAttributes($stored->getAttributes(), true);

            return true;
        });
    }

    /**
     * A household by public id.
     *
     * @param  string  $publicId  The id.
     */
    #[\Override]
    public function find(string $publicId): ?Household
    {
        if (PublicId::fromText($publicId) instanceof Refusal) {
            return null;
        }

        return Household::query()->where('public_id', $publicId)->first();
    }

    /**
     * The household a person is in.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function of(Person $person): ?Household
    {
        $membership = $this->membership($person);

        return $membership === null ? null : Household::query()->whereKey($membership->household_id)->first();
    }

    /**
     * Who pays.
     *
     * @param  Household  $household  The household.
     */
    #[\Override]
    public function payer(Household $household): Person
    {
        return Person::query()->whereKey($household->payer_person_id)->firstOrFail();
    }

    /**
     * Everyone in it.
     *
     * @param  Household  $household  The household.
     * @return list<Person>
     */
    #[\Override]
    public function people(Household $household): array
    {
        $ids = HouseholdMember::query()->where('household_id', $household->id)->pluck('person_id')->all();

        return array_values(Person::query()->whereKey($ids)->orderBy('name')->orderBy('id')->get()->all());
    }

    /**
     * The household's stored row, locked until the transaction ends.
     *
     * @param  Household  $household  The household as the caller holds it.
     *
     * @throws RecordGone When it is not stored.
     */
    private function locked(Household $household): Household
    {
        $stored = Household::query()->whereKey($household->id)->lockForUpdate()->first();
        if ($stored === null) {
            throw new RecordGone('The household is not stored.');
        }

        return $stored;
    }

    /**
     * The person's place in a household, if they have one.
     *
     * @param  Person  $person  The person.
     */
    private function membership(Person $person): ?HouseholdMember
    {
        return HouseholdMember::query()->where('person_id', $person->id)->first();
    }

    /**
     * The refusal for a person who is in another household.
     */
    private function inAnother(): Refusal
    {
        return new Refusal(RefusalCode::HouseholdConflict, 'That person is already paid for in another household.', 'A person is in at most one household; they leave the other first.');
    }

    /**
     * The refusal for a person who is not in the household.
     */
    private function notIn(): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'That person is not in this household.', 'The person named is not one of the household\'s people.');
    }
}
