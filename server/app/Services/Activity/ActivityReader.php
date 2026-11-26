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
use App\Support\Activity\ActivityBound;
use App\Support\Activity\ActivityEntry;
use App\Support\Activity\ActivityLine;
use App\Support\Activity\ActivityPage;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Pagination\Cursor;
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
 * The order is the moment, newest first, then the type, in the order of its cases, then each source's
 * own order. The cursor is the point of the last line given: its moment to the microsecond, its type
 * and its record, sealed as every cursor is. Each source is asked for one line more than the limit,
 * from where the point stands in that source's terms, and the lines are merged and cut: one small read
 * for each source, and two pages neither repeat nor skip a line.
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

    /** How a moment is written into the cursor: with its microseconds and its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The names of the cursor's three parts. */
    private const array CURSOR_PARTS = ['at', 'type', 'id'];

    /**
     * @param  ActivitySources  $sources  Every type and its source.
     * @param  PermissionAnswer  $permissions  Whether the caller holds a type's permission for the person.
     * @param  ReauthenticationVerifier  $reauthentications  Whether the caller has given a recent reauthentication.
     * @param  CursorPager  $cursors  Seals and opens the cursor.
     * @param  ConnectionResolverInterface  $connections  The connection each source is asked under a savepoint of. Its default connection is asked at each call.
     * @param  LoggerInterface  $log  Where a source's fault is written.
     * @param  AuditPath  $audit  Records the reading of a person whose look-up is recorded.
     */
    public function __construct(
        private ActivitySources $sources,
        private PermissionAnswer $permissions,
        private ReauthenticationVerifier $reauthentications,
        private CursorPager $cursors,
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
        $point = null;
        if ($cursor !== null) {
            $point = $this->open($cursor);
            if ($point === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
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

        $entries = [];
        foreach ($asked as $source) {
            $bound = $this->boundFor($source->type(), $point);
            foreach ($this->linesOf($source, $person, $bound, $limit + 1) as $line) {
                $entries[] = new ActivityEntry($source->type(), $line);
            }
        }
        $this->recordLookUp($caller, $person, $asked);
        // Stable, so lines of one source at one moment keep that source's own order.
        usort($entries, static fn (ActivityEntry $a, ActivityEntry $b): int => [$b->line->at, self::rank($a->type)] <=> [$a->line->at, self::rank($b->type)]);
        $more = count($entries) > $limit;
        $entries = array_slice($entries, 0, $limit);
        $last = $entries === [] ? null : $entries[count($entries) - 1];
        $total = $counted ? $this->total($asked, $person) : null;

        return new ActivityPage(
            $entries,
            $more && $last !== null ? $this->seal($last) : null,
            $total === null ? null : min($total, CursorPager::COUNT_LIMIT),
            $total === null ? null : $total > CursorPager::COUNT_LIMIT,
            $offered,
            $waiting,
        );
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
     * Where a type's lines begin, from the point of the last line given.
     *
     * @param  ActivityType  $type  The type asked.
     * @param  ?array{at: \DateTimeImmutable, type: ActivityType, id: PublicId}  $point  The last line given; null for the first page.
     */
    private function boundFor(ActivityType $type, ?array $point): ActivityBound
    {
        if ($point === null) {
            return ActivityBound::newest();
        }

        return match (self::rank($type) <=> self::rank($point['type'])) {
            -1 => ActivityBound::before($point['at']),
            0 => ActivityBound::afterLine($point['at'], $point['id']),
            1 => ActivityBound::atOrBefore($point['at']),
        };
    }

    /**
     * A source's lines, asked under a savepoint that is rolled back whatever it answers, and held to the
     * bound and the limit; none where it threw, its fault logged.
     *
     * @param  ActivitySource  $source  The source.
     * @param  Person  $person  The person.
     * @param  ActivityBound  $bound  Where its lines begin.
     * @param  int  $limit  The most lines.
     * @return list<ActivityLine>
     */
    private function linesOf(ActivitySource $source, Person $person, ActivityBound $bound, int $limit): array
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
        $kept = array_values(array_filter($lines, static fn (ActivityLine $line): bool => $bound->admitsMoment($line->at)));

        return array_slice($kept, 0, $limit);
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

    /**
     * A type's place among lines at one moment.
     *
     * @param  ActivityType  $type  The type.
     */
    private static function rank(ActivityType $type): int
    {
        return (int) array_search($type, ActivityType::cases(), true);
    }

    /**
     * The cursor that goes on after a line.
     *
     * @param  ActivityEntry  $last  The last line given.
     */
    private function seal(ActivityEntry $last): string
    {
        return $this->cursors->seal(new Cursor([
            'at' => $last->line->at->format(self::MOMENT_FORMAT),
            'type' => $last->type->value,
            'id' => $last->line->recordId->value,
        ]));
    }

    /**
     * The point a cursor holds, when this list sealed it.
     *
     * @param  string  $sealed  The cursor as sent.
     * @return ?array{at: \DateTimeImmutable, type: ActivityType, id: PublicId} Null for a cursor not sealed
     *                                                                          here, changed, or sealed for
     *                                                                          another list.
     */
    private function open(string $sealed): ?array
    {
        $parameters = $this->cursors->open($sealed)?->toArray();
        if ($parameters === null) {
            return null;
        }
        unset($parameters['_pointsToNextItems']);
        if (array_keys($parameters) !== self::CURSOR_PARTS || ! is_string($parameters['at']) || ! is_string($parameters['type']) || ! is_string($parameters['id'])) {
            return null;
        }
        $type = ActivityType::tryFrom($parameters['type']);
        $id = PublicId::fromText($parameters['id']);
        $at = \DateTimeImmutable::createFromFormat(self::MOMENT_FORMAT, $parameters['at']);
        if ($type === null || $id instanceof Refusal || $at === false) {
            return null;
        }

        return ['at' => CarbonImmutable::instance($at)->utc()->toDateTimeImmutable(), 'type' => $type, 'id' => $id];
    }
}
