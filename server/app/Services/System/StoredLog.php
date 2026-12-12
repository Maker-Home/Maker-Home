<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Enums\System\LogLevel;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\System\LogFilter;
use App\Support\System\LogLine;
use App\Support\Tasks\FaultFingerprints;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The stored log (docs/design.md LOG-4, LOG-6): the one writer, reader and purger of `log_entries`, a
 * working table.
 *
 * Each line has an id of its own, a random one made when it is stored (R107): the id an answer gives it,
 * a filter takes, and the system faults task list names it by. A line at error is stored with its fingerprint
 * ({@see FaultFingerprints::ofLogLine()}), worked out once as it is written: the lines of one fingerprint are
 * one item of the system faults task list, and a filter takes it, so the item leads to its lines. The line never
 * changes, so its fingerprint cannot go stale.
 *
 * Lines are written through a working store on a connection of their own, which autocommits each one,
 * so a line is kept whether or not the request that logged it commits: the lines of a refused or failed
 * call are the ones most looked for. Reading and purging use the default connection.
 */
final readonly class StoredLog
{
    /** The connection lines are written on, set up beside the default one by the system part. */
    public const string CONNECTION = 'storedLog';

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** How the context is written as JSON. */
    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /**
     * @param  WorkingStore  $ownConnection  Writes on the stored log's own connection.
     * @param  WorkingStore  $store  Reads and purges on the default connection.
     * @param  CursorPager  $pager  Pages a search.
     * @param  ClockInterface  $clock  The time now.
     * @param  PublicIdGenerator  $ids  Gives each line its id.
     */
    public function __construct(
        private WorkingStore $ownConnection,
        private WorkingStore $store,
        private CursorPager $pager,
        private ClockInterface $clock,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * Keep one line.
     *
     * @param  LogLine  $line  The line.
     */
    public function write(LogLine $line): void
    {
        $context = json_encode((object) $line->context, self::JSON_FLAGS);
        $id = $this->ids->next()->value;
        $fingerprint = $line->level === LogLevel::Error ? FaultFingerprints::ofLogLine($line->message, $line->context) : null;
        $this->ownConnection->write(WorkingTable::LogEntries, static fn (Builder $entries): bool => $entries->insert([
            'public_id' => $id,
            'at' => $line->at->format(self::MOMENT_FORMAT),
            'level' => $line->level->value,
            'message' => $line->message,
            'request_id' => $line->requestId,
            'person_id' => $line->personId,
            'context' => $context === false ? '{}' : $context,
            'fingerprint' => $fingerprint,
        ]));
    }

    /**
     * One page of the lines a filter asks for, the newest first.
     *
     * @param  LogFilter  $filter  Which lines.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<object{public_id: string, at: string, level: string, message: string, request_id: ?string, person_id: ?string, context: string, fingerprint: ?string}>|Refusal
     *                                                                                                                                                                             A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(LogFilter $filter, PageRequest $page): Page|Refusal
    {
        $query = $this->store->table(WorkingTable::LogEntries)->select(['id', 'public_id', 'at', 'level', 'message', 'request_id', 'person_id', 'context', 'fingerprint']);
        if ($filter->id !== null) {
            $query->where('public_id', $filter->id);
        }
        if ($filter->fingerprint !== null) {
            $query->where('fingerprint', $filter->fingerprint);
        }
        if ($filter->from !== null) {
            $query->where('at', '>=', $filter->from->format(self::MOMENT_FORMAT));
        }
        if ($filter->to !== null) {
            $query->where('at', '<', $filter->to->format(self::MOMENT_FORMAT));
        }
        if ($filter->requestId !== null) {
            $query->where('request_id', $filter->requestId);
        }
        if ($filter->personId !== null) {
            $query->where('person_id', $filter->personId);
        }
        if ($filter->level !== null) {
            $query->whereIn('level', array_map(static fn (LogLevel $level): string => $level->value, $filter->level->andAbove()));
        }

        /** @var Page<object{public_id: string, at: string, level: string, message: string, request_id: ?string, person_id: ?string, context: string, fingerprint: ?string}>|Refusal */
        return $this->pager->page($query->orderByDesc('id'), $page);
    }

    /**
     * Remove the lines older than the days given (LOG-6).
     *
     * @param  int  $keepDays  How many days a line is kept, 1 or more.
     * @return int How many lines were removed.
     */
    public function purge(int $keepDays): int
    {
        $before = CarbonImmutable::instance($this->clock->now())->utc()->subDays(max(1, $keepDays))->format(self::MOMENT_FORMAT);

        return $this->store->write(WorkingTable::LogEntries, static fn (Builder $entries): int => $entries->where('at', '<', $before)->delete());
    }
}
