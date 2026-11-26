<?php

declare(strict_types=1);

namespace App\Services\Activity;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\Activity\SensitiveActivitySource;
use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Reauthentication;
use App\Models\People\Person;
use App\Services\Audit\AuditPath;
use App\Support\Activity\ActivityEntry;
use App\Support\Activity\ActivityLine;
use App\Support\Activity\ActivityPage;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\MergedBound;
use App\Support\Api\MergedPager;
use App\Support\Api\PageRequest;
use App\Support\Api\TokenChoice;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * A person's activity, one list in time order (docs/design.md ADM-2, R525, P6): the lines of every
 * source in {@see ActivitySources} merged when asked, from records the parts already keep. Nothing is
 * stored.
 *
 * Each type has its own gate. A source is asked only where the caller holds its permission for this
 * person; otherwise it gives no line and its type is not offered. A source that asks a reauthentication is asked
 * only once the caller has given a recent one, which this class asks the verifier itself, once a call
 * and only where such a type is asked for; without it the type is offered, gives no line and is named
 * as waiting.
 *
 * The list is paged by the shared pager of merged sources ({@see MergedPager}), which owns the cursor,
 * each source's bound, the merge and the cut. The order is the moment, newest first, then the type, in
 * the order of its cases, then each source's own order, its line's record the key. Every type is named
 * to the pager, a type not asked giving nothing, so a cursor at a line of any type is read as it was
 * given.
 *
 * A source reads and never writes, and that is held: each is asked under a transaction of this class's
 * own, a savepoint inside the caller's, which is rolled back whatever it answers. One that throws is
 * left out, logged at error with its type and the class of what it threw and never its message (LOG-3),
 * and the caller's transaction stays usable for the others.
 *
 * Asking a source whose look-up is recorded ({@see SensitiveActivitySource}) is a reading of the person
 * (ACC-13, AUD-2): one sensitive read is recorded on them, through the audit part's one way and outside
 * the savepoints, once a call in which such a source was asked, whatever it found, and never where the
 * caller is the person. One held back for want of a reauthentication was not asked, and records nothing.
 */
final readonly class ActivityReader
{
    /** The operation that reads the list, for the reauthentication a source asks. */
    public const string OPERATION_ID = 'listPersonActivity';

    /**
     * @param  ActivitySources  $sources  Every type and its source.
     * @param  PermissionAnswer  $permissions  Whether the caller holds a type's permission for the person.
     * @param  ReauthenticationVerifier  $reauthentications  Whether the caller has given a recent reauthentication.
     * @param  CursorPager  $cursors  Counts under the count's time limit.
     * @param  MergedPager  $pager  Pages the merged lines.
     * @param  ConnectionResolverInterface  $connections  The connection each source is asked under a savepoint of. Its default connection is asked at each call.
     * @param  LoggerInterface  $log  Where a source's fault is written.
     * @param  AuditPath  $audit  Records the reading of a person whose look-up is recorded.
     */
    public function __construct(
        private ActivitySources $sources,
        private PermissionAnswer $permissions,
        private ReauthenticationVerifier $reauthentications,
        private CursorPager $cursors,
        private MergedPager $pager,
        private ConnectionResolverInterface $connections,
        private LoggerInterface $log,
        private AuditPath $audit,
    ) {}

    /**
     * One page of the person's activity.
     *
     * @param  Caller  $caller  Who is calling, already let read the list for this person.
     * @param  Person  $person  The person the path named.
     * @param  ?list<ActivityType>  $types  Only lines of these types; null for every type offered.
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     * @param  int  $limit  The most lines, at least 1.
     * @param  bool  $counted  Whether the page carries the list's total: the sum over the sources asked of
     *                         the lines each gives; a source held back for a reauthentication counts nothing.
     * @return ActivityPage|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Caller $caller, Person $person, ?array $types, ?string $cursor, int $limit, bool $counted = false): ActivityPage|Refusal
    {
        $offered = [];
        $asked = [];
        $waiting = [];
        $proven = null;
        foreach ($this->sources->types() as $type) {
            $source = $this->sources->sourceOf($type);
            // A personal token its person narrowed reads only the sources of the areas it was given (API-18).
            if (! TokenChoice::givesAreaOf($caller, ...$source->permissions()) || $this->permissions->forRecord($caller, $source->permissions(), $person) !== true) {
                continue;
            }
            $offered[] = $type;
            if ($types !== null && ! in_array($type, $types, true)) {
                continue;
            }
            if ($source->asksReauthentication()) {
                $proven ??= $this->reauthentications->hasReauthentication($caller, Reauthentication::Recent, self::OPERATION_ID, [$person->public_id]);
                if (! $proven) {
                    $waiting[] = $type;

                    continue;
                }
            }
            $asked[] = $source;
        }

        $byType = [];
        foreach ($asked as $source) {
            $byType[$source->type()->value] = $source;
        }
        $sources = [];
        foreach (ActivityType::cases() as $type) {
            $source = $byType[$type->value] ?? null;
            $sources[$type->value] = $source === null
                ? static fn (): array => []
                : fn (MergedBound $bound, int $limit): array => array_map(static fn (ActivityLine $line): ActivityEntry => new ActivityEntry($source->type(), $line), $this->linesOf($source, $person, $bound, $limit));
        }
        $total = $counted ? $this->total($asked, $person) : null;
        $page = $this->pager->page(
            $sources,
            new PageRequest($cursor, $limit, $counted),
            static fn (ActivityEntry $entry): \DateTimeImmutable => $entry->line->at,
            static fn (ActivityEntry $entry): string => $entry->line->recordId->value,
            $total,
        );
        if ($page instanceof Refusal) {
            return $page;
        }
        $this->recordLookUp($caller, $person, $asked);

        return new ActivityPage($page->items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore, $offered, $waiting);
    }

    /**
     * How many lines the sources asked give of the person together, each source's count under the
     * count's time limit and a savepoint that is rolled back whatever it answers; a source that throws
     * counts nothing, as it gives nothing, and its fault is logged.
     *
     * @param  list<ActivitySource>  $asked  The sources asked.
     * @param  Person  $person  The person.
     * @return ?int Null where the database stopped a count for its time.
     */
    private function total(array $asked, Person $person): ?int
    {
        $total = 0;
        foreach ($asked as $source) {
            $before = $this->connections->connection()->transactionLevel();
            try {
                $one = $this->cursors->limited($this->connections->connection(), static fn (): int => $source->count($person));
            } catch (\Throwable $fault) {
                $this->rollBackTo($before);
                $this->log->error('An activity source failed and its lines are left out', ['type' => $source->type()->value, 'fault' => $fault::class]);

                continue;
            }
            if ($one === null) {
                return null;
            }
            $total += $one;
        }

        return $total;
    }

    /**
     * Record one sensitive read of the person where a source whose look-up is recorded was asked, but for
     * the caller themselves (ACC-13, AUD-2).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person the path named.
     * @param  list<ActivitySource>  $asked  The sources asked in this call.
     */
    private function recordLookUp(Caller $caller, Person $person, array $asked): void
    {
        if ($caller->personId?->value === $person->public_id) {
            return;
        }
        foreach ($asked as $source) {
            if ($source instanceof SensitiveActivitySource) {
                $this->audit->recordSensitiveRead($person);

                return;
            }
        }
    }

    /**
     * A source's lines, asked under a savepoint that is rolled back whatever it answers, and held to the
     * limit; none where it threw, its fault logged. The pager holds them to the bound.
     *
     * @param  ActivitySource  $source  The source.
     * @param  Person  $person  The person.
     * @param  MergedBound  $bound  Where its lines begin.
     * @param  int  $limit  The most lines.
     * @return list<ActivityLine>
     */
    private function linesOf(ActivitySource $source, Person $person, MergedBound $bound, int $limit): array
    {
        $before = $this->connections->connection()->transactionLevel();
        $this->connections->connection()->beginTransaction();
        try {
            $lines = $source->lines($person, $bound, $limit);
        } catch (\Throwable $fault) {
            $this->rollBackTo($before);
            $this->log->error('An activity source failed and its lines are left out', ['type' => $source->type()->value, 'fault' => $fault::class]);

            return [];
        }
        $this->rollBackTo($before);

        return array_slice($lines, 0, $limit);
    }

    /**
     * Roll back every level above the one the call found, so nothing a source wrote is kept.
     *
     * @param  int  $level  The level of transactions the call found.
     */
    private function rollBackTo(int $level): void
    {
        while ($this->connections->connection()->transactionLevel() > $level) {
            $this->connections->connection()->rollBack();
        }
    }
}
