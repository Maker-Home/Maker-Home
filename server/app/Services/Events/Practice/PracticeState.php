<?php

declare(strict_types=1);

namespace App\Services\Events\Practice;

use App\Services\Events\EventDays;
use App\Support\PublicId;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;

/**
 * What was pressed on one person's practice class (docs/design.md EVT-48), kept in the cache every server
 * process shares, under the person, until the day ends where the organization is or until Start over. It is
 * working state, and no record: nothing reads it but the practice class, it is in no audit trail, and a day's
 * end forgets it. A change is made under the cache's lock on the person, so two presses at once are made one
 * after the other. The day's first read of it starts it, at that moment, which the class's one meeting is
 * timed from.
 *
 * The state is an array of plain values: when the class was first read (`opened`), Start class (`started`), End
 * class (`ended`), Submit attendance (`submitted`), each person's marks (`people`), the event walk-in codes
 * (`walkIn`, `walkInNumber`, `walkInAt`, `joined`), the signature requests (`requests`), the scans pressed
 * (`scans`), the change requests (`changes`), the links (`links`), the course's
 * text (`course`), the messages sent (`messages`), the reimbursement requests (`reimbursements`), the links
 * sent by email in the last hour (`emails`) and the broadcasts sent (`broadcasts`), as {@see PracticeAnswerer}
 * and {@see PracticeAnswers} read it. Each list keeps its newest entries alone, and the whole a most number of
 * bytes ({@see self::bounded()}), so a day of presses never grows it past what the card can show.
 */
final readonly class PracticeState
{
    /** What the state is kept under in the cache, before the person's id. */
    private const string KEY = 'practiceClass:';

    /** How long a change waits for the lock on the person, in seconds. */
    private const int WAIT_SECONDS = 5;

    /** How long the lock is held at most, in seconds. */
    private const int LOCK_SECONDS = 10;

    /** The most replies kept, the newest: as many as a thread's page shows. */
    public const int MOST_MESSAGES = 50;

    /** The most reimbursement requests kept, the newest: as many as the card shows. */
    public const int MOST_REIMBURSEMENTS = 25;

    /** The most signature requests kept, the newest: the card draws each person's newest. */
    public const int MOST_REQUESTS = 20;

    /** The most event walk-in codes kept, the newest: the card draws the newest. */
    public const int MOST_WALK_IN_CODES = 10;

    /** The most change requests kept, the newest: one waits at a time. */
    public const int MOST_CHANGES = 10;

    /** The most links sent by email kept for the class's limit in the hour, the newest. */
    public const int MOST_EMAILS = 200;

    /** The most bytes the whole state takes, written as JSON: past it, the oldest entries of the longest list are dropped. */
    public const int MOST_BYTES = 262_144;

    /** The lists of the state, each with the most of its entries kept, the newest by their number. */
    private const array LISTS = [
        'messages' => self::MOST_MESSAGES,
        'reimbursements' => self::MOST_REIMBURSEMENTS,
        'requests' => self::MOST_REQUESTS,
        'walkInAt' => self::MOST_WALK_IN_CODES,
        'changes' => self::MOST_CHANGES,
        'emails' => self::MOST_EMAILS,
    ];

    /**
     * @param  Repository  $cache  The cache every server process shares.
     * @param  EventDays  $days  Now, and where the organization's day ends.
     */
    public function __construct(
        private Repository $cache,
        private EventDays $days,
    ) {}

    /**
     * The state of a person's practice class, started now where none is kept today.
     *
     * @param  PublicId  $personId  The person.
     * @return array<string, mixed>
     */
    public function read(PublicId $personId): array
    {
        return $this->change($personId, static fn (array $state): array => $state);
    }

    /**
     * Change the state of a person's practice class, under the lock on the person, and keep it until the day
     * ends.
     *
     * @param  PublicId  $personId  The person.
     * @param  \Closure(array<string, mixed>): array<string, mixed>  $change  The state changed, from the state as it stands.
     * @return array<string, mixed> The state as it now stands.
     */
    public function change(PublicId $personId, \Closure $change): array
    {
        $key = self::KEY.$personId->value;
        $store = $this->cache->getStore();
        $made = function () use ($key, $change): array {
            $kept = $this->cache->get($key);
            $state = self::bounded($change(is_array($kept) && is_int($kept['opened'] ?? null) ? $kept : self::fresh($this->days->now())));
            if ($state !== $kept) {
                $this->cache->put($key, $state, $this->untilDayEnds());
            }

            return $state;
        };
        if (! $store instanceof LockProvider) {
            return $made();
        }
        $result = $store->lock($key.':lock', self::LOCK_SECONDS)->block(self::WAIT_SECONDS, $made);
        if (! is_array($result)) {
            throw new \LogicException('A change of the practice class answers its state.');
        }

        return $result;
    }

    /**
     * Put a person's practice class in a state of its own, as Start over does, and keep it until the day ends.
     *
     * @param  PublicId  $personId  The person.
     * @param  array<string, mixed>  $state  The state.
     */
    public function put(PublicId $personId, array $state): void
    {
        $this->change($personId, static fn (array $kept): array => $state);
    }

    /**
     * The state of a practice class first read now: nothing pressed.
     *
     * @param  \DateTimeImmutable  $now  Now.
     * @return array<string, mixed>
     */
    public static function fresh(\DateTimeImmutable $now): array
    {
        return [
            'opened' => $now->getTimestamp(),
            'started' => null,
            'ended' => null,
            'submitted' => null,
            'people' => [],
            'walkIn' => null,
            'walkInNumber' => 0,
            'joined' => false,
            'scans' => 0,
            'links' => [],
            'course' => null,
            'messages' => [],
            'reimbursements' => [],
            'requests' => [],
            'walkInAt' => [],
            'changes' => [],
            'emails' => [],
            'broadcasts' => 0,
        ];
    }

    /**
     * The state held to its bounds: each list to its newest entries ({@see self::LISTS}), and the whole to
     * {@see self::MOST_BYTES}, the oldest entry of the longest list dropped until it fits.
     *
     * @param  array<string, mixed>  $state  The state.
     * @return array<string, mixed>
     */
    public static function bounded(array $state): array
    {
        foreach (self::LISTS as $list => $most) {
            $entries = is_array($state[$list] ?? null) ? $state[$list] : [];
            ksort($entries);
            $state[$list] = array_slice($entries, -$most, null, true);
        }
        while (strlen((string) json_encode($state)) > self::MOST_BYTES) {
            $longest = null;
            foreach (array_keys(self::LISTS) as $list) {
                if ($state[$list] !== [] && ($longest === null || count($state[$list]) > count($state[$longest]))) {
                    $longest = $list;
                }
            }
            if ($longest === null) {
                break;
            }
            $state[$longest] = array_slice($state[$longest], 1, null, true);
        }

        return $state;
    }

    /**
     * How long from now until the day ends where the organization is.
     */
    private function untilDayEnds(): \DateTimeImmutable
    {
        $today = $this->days->dayOf($this->days->now());

        return $this->days->startOf(EventDays::daysAfter($today, 1));
    }
}
