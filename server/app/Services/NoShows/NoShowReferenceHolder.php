<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\NoShows\RegistrationBlockState;
use App\Models\NoShows\NoShowAppeal;
use App\Models\NoShows\RegistrationBlock;
use App\Models\Registrations\Registration;
use App\Services\Sessions\SessionDays;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * The no-shows' references to people, for a merge (docs/design.md MEM-14, EVT-21): a block names its
 * person, who decided it and who ended it, a registration who acknowledged it as a no-show and who
 * excused it, and an appeal who declined it; each moves to the person kept. One block of a person waits at a time, so where both people
 * have one waiting, the one of the person merged is withdrawn, and the kept person's ladder decides what
 * waits next. Nothing moves while the migration of the no-shows' records is pending, and no appeal while
 * that of the appeals is.
 */
final readonly class NoShowReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  NoShowsTable  $table  Whether the no-shows' records are there yet.
     * @param  SessionDays  $days  The moment a block that waited is withdrawn.
     * @param  NoShowAppealsTable  $appeals  Whether the appeals' records are there yet.
     */
    public function __construct(private NoShowsTable $table, private SessionDays $days, private NoShowAppealsTable $appeals) {}

    /**
     * A merge is never refused for a no-show or a block.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move each column that names the person merged, through the audit path, the waiting block of the
     * person merged withdrawn where the person kept has one.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        if (! $this->table->isThere()) {
            return;
        }
        $keptWaits = RegistrationBlock::query()->where('person_id', $merge->to->id)->where('state', RegistrationBlockState::Pending->value)->exists();
        if ($keptWaits) {
            foreach (RegistrationBlock::query()->where('person_id', $merge->from->id)->where('state', RegistrationBlockState::Pending->value)->get()->all() as $block) {
                $block->state = RegistrationBlockState::Withdrawn;
                $block->decided_at = CarbonImmutable::instance($this->days->now());
                $block->save();
            }
        }
        foreach (RegistrationBlock::PERSON_COLUMNS as $column) {
            foreach (RegistrationBlock::query()->where($column, $merge->from->id)->orderBy('id')->get()->all() as $block) {
                $block->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
        foreach (Registration::NO_SHOW_PERSON_COLUMNS as $column) {
            foreach (Registration::query()->where($column, $merge->from->id)->orderBy('id')->get()->all() as $registration) {
                $registration->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
        if (! $this->appeals->isThere()) {
            return;
        }
        foreach (NoShowAppeal::PERSON_COLUMNS as $column) {
            foreach (NoShowAppeal::query()->where($column, $merge->from->id)->orderBy('id')->get()->all() as $appeal) {
                $appeal->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
