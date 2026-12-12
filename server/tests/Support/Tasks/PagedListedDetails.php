<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Contracts\Tasks\PagedTaskListReader;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A task list reader for tests that reads a page as a reader in the database does: it answers the facts it
 * was given, its query a list of them written into the statement, and counts how often it was read whole,
 * counted and asked for its query.
 */
final class PagedListedDetails implements PagedTaskListReader
{
    /** How many times its items were asked for whole. */
    public int $asked = 0;

    /** How many times it was counted. */
    public int $counted = 0;

    /** How many times its query was asked for. */
    public int $paged = 0;

    /**
     * @param  list<TaskDetails>  $details  The items it answers.
     */
    public function __construct(public array $details) {}

    /**
     * The items it was given.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        $this->asked++;

        return $this->details;
    }

    /**
     * How many items it was given.
     */
    #[\Override]
    public function count(): int
    {
        $this->counted++;

        return count($this->details);
    }

    /**
     * The item it was given about one record.
     *
     * @param  PublicId  $recordId  The record's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        foreach ($this->details as $detail) {
            if ($detail->recordId->value === $recordId->value) {
                return $detail;
            }
        }

        return null;
    }

    /**
     * Its facts as a query, in the order of every task list's list: when each began, then its id compared
     * byte by byte, each under a name.
     */
    #[\Override]
    public function getOrderedQuery(): Builder
    {
        $this->paged++;
        $rows = [];
        $bindings = [];
        foreach ($this->details as $index => $detail) {
            $rows[] = '(?::int, ?::timestamptz, ?::text COLLATE "C")';
            $bindings = [...$bindings, $index, CarbonImmutable::instance($detail->since)->utc()->format('Y-m-d H:i:s.u').'+00', $detail->recordId->value];
        }
        $listed = $rows === []
            ? 'SELECT NULL::int AS fact, NULL::timestamptz AS since, NULL::text AS id WHERE false'
            : 'SELECT * FROM (VALUES '.implode(', ', $rows).') AS listed(fact, since, id)';

        return DB::query()->fromRaw("({$listed}) AS facts", $bindings)->orderBy('since')->orderBy('id');
    }

    /**
     * The facts of rows its query read.
     *
     * @param  list<object>  $rows  The rows.
     * @return list<TaskDetails>
     */
    #[\Override]
    public function getTasksFromRows(array $rows): array
    {
        return array_map(fn (object $row): TaskDetails => $this->details[(int) ($row->fact ?? -1)], $rows);
    }
}
