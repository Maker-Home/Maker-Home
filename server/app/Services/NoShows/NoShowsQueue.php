<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\Queues\QueueReader;
use App\Enums\Queues\QueueRecordType;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;

/**
 * The board's queue of no-shows to confirm (docs/design.md EVT-21, QUE-2, QUE-3): each block from
 * registering while it waits, about its person, since it was made. It leaves by itself when it is
 * approved, declined or withdrawn; nothing is stored to say it is in the queue. Nothing waits while the
 * migration of the no-shows' records is pending.
 */
final readonly class NoShowsQueue implements QueueReader
{
    /**
     * @param  RegistrationBlockRecords  $records  The blocks waiting.
     * @param  NoShowsTable  $table  Whether the no-shows' records are there yet.
     */
    public function __construct(
        private RegistrationBlockRecords $records,
        private NoShowsTable $table,
    ) {}

    /**
     * Every block waiting.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        return $this->table->isThere() ? $this->factsOf(array_values($this->records->pending()->get()->all())) : [];
    }

    /**
     * How many blocks wait.
     */
    #[\Override]
    public function count(): int
    {
        return $this->table->isThere() ? $this->records->pending()->count() : 0;
    }

    /**
     * One block, while it waits.
     *
     * @param  PublicId  $recordId  The block's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        return $this->table->isThere() ? ($this->factsOf(array_values($this->records->pending()->where('public_id', $recordId->value)->get()->all()))[0] ?? null) : null;
    }

    /**
     * The items of some blocks, with their people read in one statement.
     *
     * @param  list<RegistrationBlock>  $blocks  The blocks.
     * @return list<QueueFact>
     */
    private function factsOf(array $blocks): array
    {
        if ($blocks === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (RegistrationBlock $block): int => $block->person_id, $blocks))))->get()->keyBy('id');
        $items = [];
        foreach ($blocks as $block) {
            $person = $people->get($block->person_id);
            $items[] = new QueueFact(QueueRecordType::RegistrationBlock, $block->publicId(), $person instanceof Person ? $person : null, $block->created_at->toDateTimeImmutable());
        }

        return $items;
    }
}
