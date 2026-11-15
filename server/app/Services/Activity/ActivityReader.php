<?php

declare(strict_types=1);

namespace App\Services\Activity;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\FreshProofVerifier;
use App\Contracts\PermissionAnswer;
use App\Enums\Activity\ActivityKind;
use App\Enums\Catalogue\FreshProof;
use App\Models\People\Person;
use App\Support\Activity\ActivityBound;
use App\Support\Activity\ActivityEntry;
use App\Support\Activity\ActivityLine;
use App\Support\Activity\ActivityPage;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Pagination\Cursor;
use Psr\Log\LoggerInterface;

/**
 * A person's activity, one list in time order (docs/design.md ADM-2, R525, P6): the lines of every
 * source in {@see ActivitySources} merged when asked, from records the parts already keep. Nothing is
 * stored.
 *
 * Each kind has its own gate. A source is asked only where the caller holds its permission for this
 * person; otherwise it gives no line and its kind is not offered. A source that asks a proof is asked
 * only once the caller has given a recent one, which this class asks the verifier itself, once a call
 * and only where such a kind is asked for; without it the kind is offered, gives no line and is named
 * as waiting.
 *
 * The order is the moment, newest first, then the kind, in the order of its cases, then each source's
 * own order. The cursor is the point of the last line given: its moment to the microsecond, its kind
 * and its record, sealed as every cursor is. Each source is asked for one line more than the limit,
 * from where the point stands in that source's terms, and the lines are merged and cut: one small read
 * for each source, and two pages neither repeat nor skip a line.
 *
 * A source reads and never writes, and that is held: each is asked under a transaction of this class's
 * own, a savepoint inside the caller's, which is rolled back whatever it answers. One that throws is
 * left out, logged at error with its kind and the class of what it threw and never its message (LOG-3),
 * and the caller's transaction stays usable for the others.
 */
final readonly class ActivityReader
{
    /** The operation that reads the list, for the proof a source asks. */
    public const string OPERATION_ID = 'listPersonActivity';

    /** How a moment is written into the cursor: with its microseconds and its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The names of the cursor's three parts. */
    private const array CURSOR_PARTS = ['at', 'kind', 'id'];

    /**
     * @param  ActivitySources  $sources  Every kind and its source.
     * @param  PermissionAnswer  $permissions  Whether the caller holds a kind's permission for the person.
     * @param  FreshProofVerifier  $proofs  Whether the caller has given a recent proof.
     * @param  CursorPager  $cursors  Seals and opens the cursor.
     * @param  ConnectionInterface  $database  The connection each source is asked under a savepoint of.
     * @param  LoggerInterface  $log  Where a source's fault is written.
     */
    public function __construct(
        private ActivitySources $sources,
        private PermissionAnswer $permissions,
        private FreshProofVerifier $proofs,
        private CursorPager $cursors,
        private ConnectionInterface $database,
        private LoggerInterface $log,
    ) {}

    /**
     * One page of the person's activity.
     *
     * @param  Caller  $caller  Who is calling, already let read the list for this person.
     * @param  Person  $person  The person the path named.
     * @param  ?list<ActivityKind>  $kinds  Only lines of these kinds; null for every kind offered.
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     * @param  int  $limit  The most lines, at least 1.
     * @return ActivityPage|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Caller $caller, Person $person, ?array $kinds, ?string $cursor, int $limit): ActivityPage|Refusal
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
        foreach ($this->sources->kinds() as $kind) {
            $source = $this->sources->sourceOf($kind);
            if ($this->permissions->forRecord($caller, $source->permission(), $person) !== true) {
                continue;
            }
            $offered[] = $kind;
            if ($kinds !== null && ! in_array($kind, $kinds, true)) {
                continue;
            }
            if ($source->asksProof()) {
                $proven ??= $this->proofs->hasProof($caller, FreshProof::Recent, self::OPERATION_ID, [$person->public_id]);
                if (! $proven) {
                    $waiting[] = $kind;

                    continue;
                }
            }
            $asked[] = $source;
        }

        $entries = [];
        foreach ($asked as $source) {
            $bound = $this->boundFor($source->kind(), $point);
            foreach ($this->linesOf($source, $person, $bound, $limit + 1) as $line) {
                $entries[] = new ActivityEntry($source->kind(), $line);
            }
        }
        // Stable, so lines of one source at one moment keep that source's own order.
        usort($entries, static fn (ActivityEntry $a, ActivityEntry $b): int => [$b->line->at, self::rank($a->kind)] <=> [$a->line->at, self::rank($b->kind)]);
        $more = count($entries) > $limit;
        $entries = array_slice($entries, 0, $limit);
        $last = $entries === [] ? null : $entries[count($entries) - 1];

        return new ActivityPage($entries, $more && $last !== null ? $this->seal($last) : null, $offered, $waiting);
    }

    /**
     * Where a kind's lines begin, from the point of the last line given.
     *
     * @param  ActivityKind  $kind  The kind asked.
     * @param  ?array{at: \DateTimeImmutable, kind: ActivityKind, id: PublicId}  $point  The last line given; null for the first page.
     */
    private function boundFor(ActivityKind $kind, ?array $point): ActivityBound
    {
        if ($point === null) {
            return ActivityBound::newest();
        }

        return match (self::rank($kind) <=> self::rank($point['kind'])) {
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
        $before = $this->database->transactionLevel();
        $this->database->beginTransaction();
        try {
            $lines = $source->lines($person, $bound, $limit);
        } catch (\Throwable $fault) {
            $this->rollBackTo($before);
            $this->log->error('An activity source failed and its lines are left out', ['kind' => $source->kind()->value, 'fault' => $fault::class]);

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
        while ($this->database->transactionLevel() > $level) {
            $this->database->rollBack();
        }
    }

    /**
     * A kind's place among lines at one moment.
     *
     * @param  ActivityKind  $kind  The kind.
     */
    private static function rank(ActivityKind $kind): int
    {
        return (int) array_search($kind, ActivityKind::cases(), true);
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
            'kind' => $last->kind->value,
            'id' => $last->line->recordId->value,
        ]));
    }

    /**
     * The point a cursor holds, when this list sealed it.
     *
     * @param  string  $sealed  The cursor as sent.
     * @return ?array{at: \DateTimeImmutable, kind: ActivityKind, id: PublicId} Null for a cursor not sealed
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
        if (array_keys($parameters) !== self::CURSOR_PARTS || ! is_string($parameters['at']) || ! is_string($parameters['kind']) || ! is_string($parameters['id'])) {
            return null;
        }
        $kind = ActivityKind::tryFrom($parameters['kind']);
        $id = PublicId::fromText($parameters['id']);
        $at = \DateTimeImmutable::createFromFormat(self::MOMENT_FORMAT, $parameters['at']);
        if ($kind === null || $id instanceof Refusal || $at === false) {
            return null;
        }

        return ['at' => CarbonImmutable::instance($at)->utc()->toDateTimeImmutable(), 'kind' => $kind, 'id' => $id];
    }
}
