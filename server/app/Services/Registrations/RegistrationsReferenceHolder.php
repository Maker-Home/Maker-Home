<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The registrations' references to people, for a merge (docs/design.md MEM-14): a registration names its
 * person, who registered them and who canceled it, and a check-in names who checked them in, and each
 * moves to the person kept. Two records both
 * registered for one event are not merged, since a person holds one registration for an event that is not
 * canceled, and a merge never chooses which seat to let go.
 */
final readonly class RegistrationsReferenceHolder implements PersonReferenceHolder
{
    /**
     * Refuse a merge of two people both registered for one event.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        $kept = Registration::query()->where('person_id', $merge->to->id)->whereNull('canceled_at')->pluck('event_id')->all();
        $both = $kept === [] ? false : Registration::query()->where('person_id', $merge->from->id)->whereNull('canceled_at')->whereIn('event_id', $kept)->exists();

        return $both
            ? new Refusal(RefusalCode::AlreadyRegistered, 'Both records are registered for the same event. Cancel one of the two registrations, then merge.', 'A person holds one registration for an event that is not canceled.')
            : null;
    }

    /**
     * Move each column that names the person merged to the person kept, through the audit path.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (Registration::PERSON_COLUMNS as $column) {
            foreach (Registration::query()->where($column, $merge->from->id)->orderBy('id')->get() as $registration) {
                $registration->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
        foreach (EventCheckIn::PERSON_COLUMNS as $column) {
            foreach (EventCheckIn::query()->where($column, $merge->from->id)->orderBy('id')->get() as $checkIn) {
                $checkIn->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
