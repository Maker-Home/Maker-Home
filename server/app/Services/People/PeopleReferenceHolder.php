<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\HookAnnouncer;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\ContactPoint;
use App\Models\People\Guardianship;
use App\Models\People\Household;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Models\People\Suspension;
use App\Support\Contract\AtMost;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The people part's own references to people, for a merge (MEM-14): contact points,
 * households and their people, guardianships, suspensions, ID checks, sign-in address changes, and
 * people merged earlier into the one merged now.
 *
 * Each row moves through its own audit path. Where the two cannot both keep a mark the kept person's
 * stays: one point of each type for messages, one place in a household now (the places either has
 * left are kept, moved to the kept person). The sign-in mark is settled by
 * the merge before this runs. A guardianship between the two, or one the kept person already has, is
 * removed. Two people in different households are not merged here: which household a person is paid
 * for in is not this part's choice.
 *
 * The person kept takes from the merged row what it lacks itself (MEM-14): a date of birth, a postal
 * address and an emergency contact, each whole, saved through the person's own audit path. Where both
 * hold a date of birth and the two differ the merge is refused, because age decides access and a
 * guardian's reach and nothing is guessed. Where the legal names differ and an ID check accepted the
 * merged person's, the merge is refused too: the checks would move and lock the kept record's name, which
 * no check accepted (MEM-13). The kept record's locked name stays where the merged one's is not locked. Where both hold a postal address or an emergency contact the
 * kept one stands and the merged one stays in its history. A suspension that holds on the merged person
 * holds on the kept one once it moves, and is announced for them as `membership.suspended`, so their
 * sign-in sessions end as any suspended person's do (MEM-10). The households the merged person pays
 * for are read under a lock, after the people, as the households' own changes take them, so a change
 * of payer made meanwhile is never overwritten.
 */
final readonly class PeopleReferenceHolder implements PersonReferenceHolder
{
    /** @var list<string> The columns of a postal address, which move together. */
    private const array POSTAL_COLUMNS = ['postal_line_1', 'postal_line_2', 'postal_line_3', 'postal_city', 'postal_region', 'postal_code', 'postal_country'];

    /** @var list<string> The columns of an emergency contact, which move together. */
    private const array EMERGENCY_CONTACT_COLUMNS = ['emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relationship'];

    /**
     * @param  SuspensionRepository  $suspensions  Whether a suspension holds on the merged person.
     * @param  HookAnnouncer  $hooks  Announces a suspension that arrives on the kept person.
     * @param  LegalNameLocks  $locks  Whether the merged person's legal name is locked.
     */
    public function __construct(
        private SuspensionRepository $suspensions,
        private HookAnnouncer $hooks,
        private LegalNameLocks $locks,
    ) {}

    /**
     * Refused when the two are in different households, hold different dates of birth, or hold different
     * legal names where an ID check accepted the merged person's.
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        [$from, $to] = [$merge->from, $merge->to];
        $fromPlace = HouseholdMember::query()->where('person_id', $from->id)->whereNull('last_day')->first();
        $toPlace = HouseholdMember::query()->where('person_id', $to->id)->whereNull('last_day')->first();
        if ($fromPlace !== null && $toPlace !== null && $fromPlace->household_id !== $toPlace->household_id) {
            return new Refusal(RefusalCode::HouseholdConflict, 'The two are paid for in different households. Take one out of their household first.', 'A merged person keeps one place in a household, so two in different households are not merged.');
        }
        if ($from->date_of_birth !== null && $to->date_of_birth !== null && $from->date_of_birth !== $to->date_of_birth) {
            return new Refusal(RefusalCode::DateOfBirthConflict, 'The two records have different dates of birth. Correct one of them, then merge.', 'Both records hold a date of birth and the two differ, and a merge never chooses between them (R74).');
        }
        if ($from->legal_name !== $to->legal_name && $this->locks->isLocked($from)) {
            return new Refusal(RefusalCode::LegalNameConflict, 'These two records have different legal names, and an ID check accepted one of them. Correct the legal name first, then merge.', 'The legal names differ and an ID check accepted the merged record\'s, whose checks would lock the kept record\'s name, and a merge never chooses between them (MEM-13, R74).');
        }
        foreach (['person_id' => 'guardian_person_id', 'guardian_person_id' => 'person_id'] as $side => $other) {
            $ties = Guardianship::query()->whereIn($side, [$from->id, $to->id])->whereNotIn($other, [$from->id, $to->id])->distinct()->count($other);
            if ($ties > AtMost::MOST_IN_RECORD) {
                $words = $side === 'person_id' ? 'guardians' : 'children on record';

                return new Refusal(RefusalCode::InvalidArgument, 'The two records have more than '.AtMost::MOST_IN_RECORD." {$words} between them. Remove some from one of them, then merge.", 'The person kept would have more than '.AtMost::MOST_IN_RECORD." {$words}, the most a person has.");
            }
        }

        return null;
    }

    /**
     * Move every reference.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from, $merge->to];
        $this->fillWhatTheKeptLacks($from, $to);
        $this->moveContactPoints($from, $to);
        $this->moveHouseholdPlace($from, $to);
        $this->moveGuardianships($from, $to);
        $arriving = $this->suspensions->findCurrent($from);
        foreach (['person_id', 'suspended_by_person_id', 'lifted_by_person_id'] as $column) {
            foreach (Suspension::query()->where($column, $from->id)->orderBy('id')->get() as $suspension) {
                $suspension->setAttribute($column, $to->id);
                $suspension->save();
            }
        }
        foreach (['person_id', 'seen_by_person_id'] as $column) {
            foreach (SignInAddressCheck::query()->where($column, $from->id)->orderBy('id')->get() as $check) {
                $check->setAttribute($column, $to->id);
                $check->save();
            }
        }
        foreach (SignInAddressChange::query()->where('person_id', $from->id)->orderBy('id')->get() as $change) {
            $change->person_id = $to->id;
            $change->save();
        }
        foreach (Person::query()->where('merged_into_person_id', $from->id)->orderBy('id')->get() as $earlier) {
            $earlier->merged_into_person_id = $to->id;
            $earlier->save();
        }
        if ($arriving !== null) {
            $this->hooks->announce(HookName::MembershipSuspended, ['personId' => $to->publicId()->value, 'suspensionId' => $arriving->publicId()->value]);
        }
    }

    /**
     * Fill the kept person's date of birth, postal address and emergency contact from the merged row,
     * each where the kept one has none, and the age the merged person stated where the kept one has
     * neither a date of birth nor a stated age (AGR-8). The stated age is written only where the merged
     * row holds one, so a merge while its migration is pending writes no such column.
     *
     * @param  Person  $from  The person merged, as stored.
     * @param  Person  $to  The person kept, as stored.
     */
    private function fillWhatTheKeptLacks(Person $from, Person $to): void
    {
        if ($to->date_of_birth === null) {
            $to->date_of_birth = $from->date_of_birth;
        }
        if ($to->date_of_birth === null && $to->statedAge() === null && $from->statedAge() !== null) {
            $to->setAttribute('stated_age', $from->statedAge()->value);
        }
        foreach ([self::POSTAL_COLUMNS, self::EMERGENCY_CONTACT_COLUMNS] as $columns) {
            $keptHasOne = array_filter($columns, static fn (string $column): bool => $to->getAttribute($column) !== null) !== [];
            if (! $keptHasOne) {
                foreach ($columns as $column) {
                    $to->setAttribute($column, $from->getAttribute($column));
                }
            }
        }
        if ($to->isDirty()) {
            $to->save();
        }
    }

    /**
     * Move the contact points, leaving the kept person's message marks where they are.
     *
     * @param  Person  $from  The person merged.
     * @param  Person  $to  The person kept.
     */
    private function moveContactPoints(Person $from, Person $to): void
    {
        $keptTypes = ContactPoint::query()->where('person_id', $to->id)->where('for_messages', true)->pluck('type')->all();
        foreach (ContactPoint::query()->where('person_id', $from->id)->orderBy('id')->get() as $point) {
            if ($point->for_messages && in_array($point->type, $keptTypes, true)) {
                $point->for_messages = false;
            }
            $point->person_id = $to->id;
            $point->save();
        }
    }

    /**
     * Move the merged person's places in households, those they have left included, their part as a
     * payer, and the places they added to a plan. Where both hold a place in the household now, the kept person's place stays with the
     * earlier of the two first days, and the merged person's is removed.
     *
     * @param  Person  $from  The person merged.
     * @param  Person  $to  The person kept.
     */
    private function moveHouseholdPlace(Person $from, Person $to): void
    {
        $toPlace = HouseholdMember::query()->where('person_id', $to->id)->whereNull('last_day')->first();
        foreach (HouseholdMember::query()->where('person_id', $from->id)->orderBy('id')->get() as $fromPlace) {
            if ($fromPlace->last_day === null && $toPlace !== null) {
                if ($fromPlace->first_day < $toPlace->first_day) {
                    $toPlace->first_day = $fromPlace->first_day;
                    $toPlace->save();
                }
                $fromPlace->delete();

                continue;
            }
            $fromPlace->person_id = $to->id;
            $fromPlace->save();
        }
        foreach (Household::query()->where('payer_person_id', $from->id)->orderBy('id')->lockForUpdate()->get() as $household) {
            $household->payer_person_id = $to->id;
            $household->save();
        }
        foreach (HouseholdMember::query()->where('added_by_person_id', $from->id)->orderBy('id')->get() as $place) {
            $place->added_by_person_id = $to->id;
            $place->save();
        }
    }

    /**
     * Move the guardianships on both sides, removing one that would tie the kept person to themselves
     * or repeat one they have.
     *
     * @param  Person  $from  The person merged.
     * @param  Person  $to  The person kept.
     */
    private function moveGuardianships(Person $from, Person $to): void
    {
        foreach (['guardian_person_id' => 'person_id', 'person_id' => 'guardian_person_id'] as $side => $other) {
            foreach (Guardianship::query()->where($side, $from->id)->orderBy('id')->get() as $tie) {
                $otherId = $tie->getAttribute($other);
                $repeats = Guardianship::query()->where($side, $to->id)->where($other, $otherId)->exists();
                if ($otherId === $to->id || $repeats) {
                    $tie->delete();

                    continue;
                }
                $tie->setAttribute($side, $to->id);
                $tie->save();
            }
        }
    }
}
