<?php

declare(strict_types=1);

namespace App\Services\DirectorySyncs;

use App\Enums\DirectorySyncs\DirectorySyncProblem;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\DirectorySyncs\DirectorySyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * When each directory sync's last run finished, and what stopped it, if anything (docs/design.md SLK-4,
 * SLK-11, D154): the working table `directory_sync_marks`, and the one way it is read and written. A
 * channel no run has finished for has no row.
 */
final readonly class DirectorySyncMarks
{
    /** How a moment is written. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes the table.
     * @param  ClockInterface  $clock  When a run finished.
     */
    public function __construct(
        private WorkingStore $store,
        private ClockInterface $clock,
    ) {}

    /**
     * Mark a channel's run finished now, with what stopped it.
     *
     * @param  int  $channelKey  The channel's row key.
     * @param  ?DirectorySyncProblem  $problem  What stopped it or held part of it over; null for nothing.
     */
    public function mark(int $channelKey, ?DirectorySyncProblem $problem): void
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT);
        $this->store->write(WorkingTable::DirectorySyncMarks, static fn (Builder $table): int => $table->upsert(
            [['directory_sync_id' => $channelKey, 'synced_at' => $now, 'problem' => $problem?->value]],
            ['directory_sync_id'],
            ['synced_at', 'problem'],
        ));
    }

    /**
     * The last run of each channel asked about that has one.
     *
     * @param  list<int>  $channelKeys  The channels' row keys.
     * @return array<int, DirectorySyncRun> By the channel's row key.
     */
    public function of(array $channelKeys): array
    {
        if ($channelKeys === []) {
            return [];
        }
        $found = [];
        foreach ($this->store->table(WorkingTable::DirectorySyncMarks)->whereIn('directory_sync_id', $channelKeys)->get(['directory_sync_id', 'synced_at', 'problem']) as $row) {
            $found[(int) $row->directory_sync_id] = new DirectorySyncRun(
                CarbonImmutable::parse((string) $row->synced_at)->utc(),
                $row->problem === null ? null : DirectorySyncProblem::tryFrom((string) $row->problem),
            );
        }

        return $found;
    }

    /**
     * Forget a channel's row, as it stops being synced.
     *
     * @param  int  $channelKey  The channel's row key.
     */
    public function forget(int $channelKey): void
    {
        $this->store->write(WorkingTable::DirectorySyncMarks, static fn (Builder $table): int => $table->where('directory_sync_id', $channelKey)->delete());
    }
}
