<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\NoShows\NoShows;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\NoShows\NoShowAppealStatus;
use App\Enums\Tasks\TaskRecordType;
use App\Models\NoShows\NoShowAppeal;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The board's task list of no-shows to confirm (docs/design.md EVT-21, EVT-22, QUE-2, QUE-3): each block from
 * registering while it waits, and each appeal of a no-show while it waits, about its person, since it was
 * made. Each leaves by itself when it is decided or withdrawn, an appeal also when it is granted; nothing
 * is stored to say it is in the task list. Nothing waits while the migration of the no-shows' records is
 * pending, and no appeal while that of the appeals is.
 */
final readonly class NoShowsTaskList implements TaskListReader
{
    /**
     * @param  RegistrationBlockRecords  $records  The blocks waiting.
     * @param  NoShowsTable  $table  Whether the no-shows' records are there yet.
     * @param  NoShows  $noShows  Whether each appealed no-show still counts.
     * @param  NoShowAppealsTable  $appealsTable  Whether the appeals' records are there yet.
     */
    public function __construct(
        private RegistrationBlockRecords $records,
        private NoShowsTable $table,
        private NoShows $noShows,
        private NoShowAppealsTable $appealsTable,
    ) {}

    /**
     * Every block waiting, then every appeal waiting.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->table->isThere() ? [...$this->getDetails(array_values($this->records->pending()->get()->all())), ...$this->appealsWaiting(null)] : [];
    }

    /**
     * How many blocks and appeals wait.
     */
    #[\Override]
    public function count(): int
    {
        return $this->table->isThere() ? $this->records->pending()->count() + count($this->appealsWaiting(null)) : 0;
    }

    /**
     * One block or appeal, while it waits.
     *
     * @param  PublicId  $recordId  The block's or the appeal's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        if (! $this->table->isThere()) {
            return null;
        }

        return $this->getDetails(array_values($this->records->pending()->where('public_id', $recordId->value)->get()->all()))[0] ?? $this->appealsWaiting($recordId)[0] ?? null;
    }

    /**
     * The items of the appeals that wait, the oldest made first, in a fixed number of statements: an
     * appeal neither declined, nor granted by an excuse or by its block ended early, whose no-show still
     * counts.
     *
     * @param  ?PublicId  $recordId  Only this appeal; null for every one.
     * @return list<TaskDetails>
     */
    private function appealsWaiting(?PublicId $recordId): array
    {
        if (! $this->appealsTable->isThere()) {
            return [];
        }
        $query = NoShowAppeal::query()->whereNull('declined_at')
            ->whereIn('event_registration_id', Registration::query()->whereNull('no_show_excused_at')->select('id'))
            ->whereNotExists(static function (QueryBuilder $ended): void {
                $ended->selectRaw('1')->from('registration_blocks')
                    ->whereColumn('registration_blocks.event_registration_id', 'no_show_appeals.event_registration_id')
                    ->whereNotNull('registration_blocks.end_reason')
                    ->whereColumn('registration_blocks.ends_at', '>=', 'no_show_appeals.created_at');
            })
            ->orderBy('created_at')->orderBy('id');
        if ($recordId !== null) {
            $query->where('public_id', $recordId->value);
        }
        /** @var list<NoShowAppeal> $appeals */
        $appeals = array_values($query->get()->all());
        if ($appeals === []) {
            return [];
        }
        /** @var array<int, Registration> $registrations */
        $registrations = Registration::query()->whereKey(array_map(static fn (NoShowAppeal $appeal): int => $appeal->event_registration_id, $appeals))->get()->keyBy('id')->all();
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))))->get()->keyBy('id')->all();
        $counts = [];
        foreach ($this->noShows->getByPerson(array_values($people)) as $ladder) {
            foreach ($ladder as $noShow) {
                $counts[$noShow->registration->id] = $noShow->counts;
            }
        }
        $items = [];
        foreach ($appeals as $appeal) {
            $registration = $registrations[$appeal->event_registration_id] ?? null;
            $person = $registration === null ? null : ($people[$registration->person_id] ?? null);
            if ($registration === null || NoShowAppealStatusService::statusOf($appeal, $registration, $counts[$registration->id] ?? false, null) !== NoShowAppealStatus::Pending) {
                continue;
            }
            $items[] = new TaskDetails(TaskRecordType::NoShowAppeal, $appeal->publicId(), $person, $appeal->created_at->toDateTimeImmutable());
        }

        return $items;
    }

    /**
     * The items of some blocks, with their people read in one statement.
     *
     * @param  list<RegistrationBlock>  $blocks  The blocks.
     * @return list<TaskDetails>
     */
    private function getDetails(array $blocks): array
    {
        if ($blocks === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (RegistrationBlock $block): int => $block->person_id, $blocks))))->get()->keyBy('id');
        $items = [];
        foreach ($blocks as $block) {
            $person = $people->get($block->person_id);
            $items[] = new TaskDetails(TaskRecordType::RegistrationBlock, $block->publicId(), $person instanceof Person ? $person : null, $block->created_at->toDateTimeImmutable());
        }

        return $items;
    }
}
