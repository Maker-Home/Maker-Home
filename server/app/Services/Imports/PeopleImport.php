<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\Households;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\PossibleDuplicates;
use App\Contracts\People\SignInAddresses;
use App\Enums\Imports\ImportLinkKind;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Integrations\ImportKind;
use App\Enums\People\ContactPointKind;
use App\Models\People\ContactPoint;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Imports\ImportedPerson;
use App\Support\Imports\ImportTally;
use App\Support\Imports\RecordRefused;
use App\Support\People\DetailsChange;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * Places a source's people and the households they name (docs/design.md MIG-2, MIG-3, MIG-25), writing
 * only through the people part's services, each record in a transaction of its own.
 *
 * A person is found by their link first. A person the source links twice, two records merged into one
 * person here, is brought up to date from the older link alone, and the other record is counted refused,
 * so two runs never write the two records over each other.
 *
 * With no link they are matched, and nothing is guessed (D189, R90). An email address is the key: a
 * person is matched by it alone, whatever their name and day of birth, but only by an address known to
 * be theirs, which is their sign-in address, an address they confirmed, or the address on a person whose
 * details an import source is in charge of, which an import wrote. An address that two people here hold,
 * or that one holds unconfirmed, matches nobody: the record is listed as not placed with why, for an
 * admin to settle, and nobody is made. An address nobody here holds, and the person is made. With no
 * email address they are matched by name, compared as the duplicate finder compares it (case and outer
 * spaces aside), and day of birth together; one candidate is linked, two or more are listed as not
 * placed, none and the person is made. A person who signs in here keeps their own details, which this
 * system is in charge of from then on (MIG-25), so the import links them, leaves their details and counts
 * the record refused.
 * Otherwise what the source gives and differs is written, and a detail the source does not give is left
 * as it is here. A run writes nothing for a person it would not change.
 *
 * A household is placed after every person is: found by its link, or made with the one person the source
 * names as its payer, and given each of its people not yet in it. One named by nobody as its payer, or
 * by two, is listed as not placed.
 */
final readonly class PeopleImport
{
    /**
     * @param  ConnectionInterface  $database  Each record's transaction.
     * @param  PersonRecords  $people  Makes and changes people.
     * @param  Households  $households  Makes households and adds people to them.
     * @param  SignInAddresses  $signIns  Whether a person signs in here.
     * @param  PossibleDuplicates  $duplicates  Whether a person made looks like someone on record.
     * @param  ImportLinks  $links  The links.
     * @param  ContactDetailsCharge  $charge  Whether an import source is in charge of a person's details.
     */
    public function __construct(
        private ConnectionInterface $database,
        private PersonRecords $people,
        private Households $households,
        private SignInAddresses $signIns,
        private PossibleDuplicates $duplicates,
        private ImportLinks $links,
        private ContactDetailsCharge $charge,
    ) {}

    /**
     * Place one record of people.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportedRecord  $record  The record.
     * @param  ImportTally  $tally  What the run has done.
     */
    public function place(int $providerId, ImportedRecord $record, ImportTally $tally): void
    {
        $tally->read(ImportKind::People, $record->outsideId);
        $imported = ImportedPerson::from($record);
        if (is_string($imported)) {
            $tally->unplaced(ImportKind::People->value, $record->outsideId, $imported);

            return;
        }
        $link = $this->links->find($providerId, ImportLinkKind::Person, $imported->outsideId);
        $person = $link === null ? null : Person::query()->whereKey($link->localId())->first();
        if ($person === null) {
            $candidates = $this->candidates($providerId, $imported);
            if (is_string($candidates)) {
                $tally->unplaced(ImportKind::People->value, $imported->outsideId, $candidates);

                return;
            }
            if (count($candidates) > 1) {
                $tally->unplaced(ImportKind::People->value, $imported->outsideId, count($candidates).' people on record match it, and none is chosen for it.');

                return;
            }
            $person = $candidates[0] ?? null;
        } elseif ($this->links->to($providerId, ImportLinkKind::Person, $person->id)?->id !== $link->id) {
            // Two records of the source lead to this person since a merge: the older link alone brings their details.
            $tally->count(ImportOutcome::Refused);

            return;
        }

        try {
            $outcome = $this->database->transaction(function () use ($providerId, $imported, $person, $link, $tally): ImportOutcome {
                if ($person === null) {
                    $made = $this->people->create(new NewPerson(
                        name: $imported->name,
                        dateOfBirth: self::dayOf($imported->dateOfBirth),
                        email: $imported->email,
                        phone: $imported->phone,
                    ));
                    $this->links->link($providerId, ImportLinkKind::Person, $imported->outsideId, $made->id);
                    if ($this->duplicates->of($made, 1) !== []) {
                        $tally->possibleDuplicates++;
                    }
                    $this->noteHousehold($imported, $made, $tally);

                    return ImportOutcome::Made;
                }
                $this->noteHousehold($imported, $person, $tally);
                $changed = $link === null;
                if ($link === null) {
                    $this->links->link($providerId, ImportLinkKind::Person, $imported->outsideId, $person->id);
                }
                if ($this->signIns->of($person) !== null) {
                    // A person who signs in here is in charge of their own details (MIG-25): linked, never overwritten.
                    return ImportOutcome::Refused;
                }

                return $this->bringUpToDate($person, $imported) || $changed ? ImportOutcome::Changed : ImportOutcome::Unchanged;
            });
        } catch (RecordRefused) {
            $outcome = ImportOutcome::Refused;
        }
        $tally->count($outcome);
    }

    /**
     * Place every household the people of a run named.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportTally  $tally  What the run has done.
     */
    public function placeHouseholds(int $providerId, ImportTally $tally): void
    {
        foreach ($tally->households() as $reference => $members) {
            $reference = (string) $reference;
            $link = $this->links->find($providerId, ImportLinkKind::Household, $reference);
            $household = $link === null ? null : Household::query()->whereKey($link->localId())->first();
            $payers = array_values(array_filter($members, static fn (array $member): bool => $member['payer']));
            if ($household === null && count($payers) !== 1) {
                $tally->unplaced(ImportTally::HOUSEHOLD_KIND, $reference, $payers === [] ? 'Nobody in it is named as its payer.' : count($payers).' of its people are named as its payer.');

                continue;
            }
            try {
                $outcome = $this->database->transaction(function () use ($providerId, $reference, $household, $payers, $members): ImportOutcome {
                    $outcome = ImportOutcome::Unchanged;
                    if ($household === null) {
                        $payer = Person::query()->whereKey($payers[0]['personId'])->firstOrFail();
                        $household = $this->households->create($payer);
                        if ($household instanceof Refusal) {
                            throw new RecordRefused($household);
                        }
                        $this->links->link($providerId, ImportLinkKind::Household, $reference, $household->id);
                        $outcome = ImportOutcome::Made;
                    }
                    foreach ($members as $member) {
                        $person = Person::query()->whereKey($member['personId'])->firstOrFail();
                        if ($this->households->of($person)?->id === $household->id) {
                            continue;
                        }
                        $added = $this->households->add($household, $person);
                        if ($added instanceof Refusal) {
                            throw new RecordRefused($added);
                        }
                        $outcome = $outcome === ImportOutcome::Made ? $outcome : ImportOutcome::Changed;
                    }

                    return $outcome;
                });
            } catch (RecordRefused) {
                $outcome = ImportOutcome::Refused;
            }
            $tally->count($outcome);
        }
    }

    /**
     * Write what the source gives that differs here, and say whether anything was written.
     *
     * @param  Person  $person  The person.
     * @param  ImportedPerson  $imported  What the source gives.
     */
    private function bringUpToDate(Person $person, ImportedPerson $imported): bool
    {
        $written = false;
        if ($person->name !== $imported->name) {
            $person = $this->people->correctName($person, $imported->name);
            $written = true;
        }
        if ($imported->dateOfBirth !== null && $person->date_of_birth !== $imported->dateOfBirth) {
            $person = $this->people->correctDateOfBirth($person, self::dayOf($imported->dateOfBirth));
            $written = true;
        }
        $changesEmail = $imported->email !== null && $this->people->email($person)?->value !== $imported->email;
        $changesPhone = $imported->phone !== null && $this->people->phone($person)?->value !== $imported->phone;
        if ($changesEmail || $changesPhone) {
            $this->people->changeDetails($person, new DetailsChange(
                changesEmail: $changesEmail,
                email: $imported->email,
                changesPhone: $changesPhone,
                phone: $imported->phone,
            ));
            $written = true;
        }

        return $written;
    }

    /**
     * The people on record a person with no link could be, among those who stand and are not linked from
     * this source: by an email address known to be theirs, or by name and day of birth where the source
     * gives no email address.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportedPerson  $imported  The person.
     * @return list<Person>|string The candidates; why the record matches nobody and is not placed, where
     *                             its address is on record but not known to be one person's.
     */
    private function candidates(int $providerId, ImportedPerson $imported): array|string
    {
        if ($imported->email !== null) {
            return $this->byEmail($providerId, $imported->email);
        }
        if ($imported->dateOfBirth === null) {
            return [];
        }
        $query = Person::query()->whereRaw('lower(btrim(name)) = lower(btrim(?))', [$imported->name])->where('date_of_birth', $imported->dateOfBirth);
        $candidates = [];
        foreach ($query->whereNull('merged_into_person_id')->orderBy('id')->get() as $person) {
            if (! $this->links->isLinked($providerId, ImportLinkKind::Person, $person->id)) {
                $candidates[] = $person;
            }
        }

        return $candidates;
    }

    /**
     * The person an email address is known to belong to (R90): the one person here who holds it, by
     * their sign-in address, an address they confirmed, or the address of a person an import source is
     * in charge of. Held by nobody, the record matches nobody and is made; held by one person who is
     * already linked from this source, it is made beside them, as another person of the source who
     * shares the address.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  string  $email  The address the source gives.
     * @return list<Person>|string The one candidate or none; why it matches nobody where it is held but
     *                             not known to be one person's.
     */
    private function byEmail(int $providerId, string $email): array|string
    {
        $points = ContactPoint::query()->where('kind', ContactPointKind::Email->value)->whereRaw('lower(value) = lower(?)', [$email])
            ->whereIn('person_id', Person::query()->select('id')->whereNull('merged_into_person_id'))->orderBy('id')->get();
        $holders = array_values(array_unique(array_map(static fn (ContactPoint $point): int => $point->person_id, $points->all())));
        if ($holders === []) {
            return [];
        }
        if (count($holders) > 1) {
            return 'Its email address is held by '.count($holders).' people here, so it is not known to be one person\'s.';
        }
        $person = Person::query()->whereKey($holders[0])->firstOrFail();
        if ($this->links->isLinked($providerId, ImportLinkKind::Person, $person->id)) {
            return [];
        }
        $known = $points->contains(static fn (ContactPoint $point): bool => $point->for_sign_in || $point->confirmed_at !== null)
            || $this->charge->isInChargeElsewhere($person);

        return $known ? [$person] : 'Its email address is on record here but is not known to be that person\'s: it is not their sign-in address and was never confirmed.';
    }

    /**
     * Note the household the source puts a person in, to be placed once every person is.
     *
     * @param  ImportedPerson  $imported  What the source gives.
     * @param  Person  $person  The person here.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function noteHousehold(ImportedPerson $imported, Person $person, ImportTally $tally): void
    {
        if ($imported->householdReference !== null) {
            $tally->household($imported->householdReference, $imported->outsideId, $person->id, $imported->paysForHousehold);
        }
    }

    /**
     * A day as the people part takes it.
     *
     * @param  ?string  $day  The day, `Y-m-d`.
     */
    private static function dayOf(?string $day): ?\DateTimeImmutable
    {
        if ($day === null) {
            return null;
        }
        $moment = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));

        return $moment === false ? null : $moment;
    }
}
