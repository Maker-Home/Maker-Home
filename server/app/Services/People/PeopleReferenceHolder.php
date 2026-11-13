<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\ContactPoint;
use App\Models\People\Guardianship;
use App\Models\People\Household;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Models\People\Suspension;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The people part's own references to people, for a merge (docs/design.md MEM-14): contact points,
 * households and their people, guardianships, suspensions, ID checks, sign-in address changes, and
 * people merged earlier into the one merged now.
 *
 * Each row moves through its own audit path. Where the two cannot both keep a mark the kept person's
 * stays: one point of each kind for messages, one place in a household now (the places either has
 * left are kept, moved to the kept person). The sign-in mark is settled by
 * the merge before this runs. A guardianship between the two, or one the kept person already has, is
 * removed. Two people in different households are not merged here: which household a person is paid
 * for in is not this part's choice.
 */
final readonly class PeopleReferenceHolder implements PersonReferenceHolder
{
    /**
     * Refused when the two are in different households.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        [$from, $to] = [$merge->from, $merge->to];
        $fromPlace = HouseholdMember::query()->where('person_id', $from->id)->whereNull('last_day')->first();
        $toPlace = HouseholdMember::query()->where('person_id', $to->id)->whereNull('last_day')->first();
        if ($fromPlace !== null && $toPlace !== null && $fromPlace->household_id !== $toPlace->household_id) {
            return new Refusal(RefusalCode::HouseholdConflict, 'The two are paid for in different households. Take one out of their household first.', 'A merged person keeps one place in a household, so two in different households are not merged.');
        }

        return null;
    }

    /**
     * Move every reference.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from, $merge->to];
        $this->moveContactPoints($from, $to);
        $this->moveHouseholdPlace($from, $to);
        $this->moveGuardianships($from, $to);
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
    }

    /**
     * Move the contact points, leaving the kept person's message marks where they are.
     *
     * @param  Person  $from  The person merged.
     * @param  Person  $to  The person kept.
     */
    private function moveContactPoints(Person $from, Person $to): void
    {
        $keptKinds = ContactPoint::query()->where('person_id', $to->id)->where('for_messages', true)->pluck('kind')->all();
        foreach (ContactPoint::query()->where('person_id', $from->id)->orderBy('id')->get() as $point) {
            if ($point->for_messages && in_array($point->kind, $keptKinds, true)) {
                $point->for_messages = false;
            }
            $point->person_id = $to->id;
            $point->save();
        }
    }

    /**
     * Move the merged person's places in households, those they have left included, and their part as
     * a payer. Where both hold a place in the household now, the kept person's place stays with the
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
        foreach (Household::query()->where('payer_person_id', $from->id)->orderBy('id')->get() as $household) {
            $household->payer_person_id = $to->id;
            $household->save();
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
