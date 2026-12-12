<?php

declare(strict_types=1);

namespace App\Services\Tasks\Details;

use App\Contracts\Tasks\PagedTaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\KeyHealth;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;
use Illuminate\Database\Eloquent\Builder;

/**
 * The tasks of the gone quiet task list (docs/design.md QUE-3, INT-14): each integration key that is
 * expected to call at least every so often and has not, as {@see KeyHealth} answers it from the keys'
 * stamps. A key leaves the task list when it calls again, when it is no longer expected to call, and when
 * it is revoked or has ended. The hook `integration.quiet` announces the same fact; the task does not
 * come from the hook and is not stored. Its count and a page of it are read in the database.
 */
final readonly class GoneQuiet implements PagedTaskListReader
{
    /**
     * @param  KeyHealth  $health  Says which keys are quiet, and when each last called.
     */
    public function __construct(private KeyHealth $health) {}

    /**
     * Every quiet key, since it went quiet: its last call, or its making when it never called, and the
     * time it was expected to call within.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->getTasksFromRows(array_values($this->quiet()->orderBy('id')->get()->all()));
    }

    /**
     * How many keys are quiet now.
     */
    #[\Override]
    public function count(): int
    {
        return $this->quiet()->count();
    }

    /**
     * One key, while it is quiet.
     *
     * @param  PublicId  $recordId  The key's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        return $this->getTasksFromRows(array_values($this->quiet()->where('public_id', $recordId->value)->get()->all()))[0] ?? null;
    }

    /**
     * The quiet keys, in the order of the task list's list, for a page to be read in the database: the moment
     * each went quiet and its id compared byte by byte, each selected under a name.
     *
     * @return Builder<IntegrationKey>
     */
    #[\Override]
    public function getOrderedQuery(): Builder
    {
        $named = $this->quiet()->select('integration_keys.*')
            ->selectRaw($this->health->quietSinceSql().' AS quiet_since')
            ->selectRaw('integration_keys.public_id COLLATE "C" AS quiet_key');

        return IntegrationKey::query()->fromSub($named, 'integration_keys')->orderBy('quiet_since')->orderBy('quiet_key');
    }

    /**
     * The keys that are quiet now.
     *
     * @return Builder<IntegrationKey>
     */
    private function quiet(): Builder
    {
        return $this->health->whereQuiet(IntegrationKey::query(), true);
    }

    /**
     * The tasks of some quiet keys, in their order.
     *
     * @param  list<object>  $rows  The keys.
     * @return list<TaskDetails>
     */
    #[\Override]
    public function getTasksFromRows(array $rows): array
    {
        $keys = array_values(array_filter($rows, static fn (object $row): bool => $row instanceof IntegrationKey));
        $details = $this->health->of($keys);
        $items = [];
        foreach ($keys as $key) {
            $from = $details[$key->id]->lastUsedAt ?? $key->created_at;
            $items[] = new TaskDetails(
                TaskRecordType::IntegrationKey,
                $key->publicId(),
                null,
                $from->addSeconds((int) $key->heartbeat_interval_seconds)->toDateTimeImmutable(),
            );
        }

        return $items;
    }
}
