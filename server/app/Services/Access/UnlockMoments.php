<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Jobs\Access\AnnounceHardwareChanged;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\Tools\Tool;
use App\Support\Access\HandUnlock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Clock\ClockInterface;

/**
 * The changes the clock brings to what a door or a tool is kept unlocked until (docs/design.md HW-7, EVT-39,
 * HW-16, P6): each is announced at its own second as `hardware.changed` to the hardware at its place. The
 * moments are the one decider's ({@see AccessDecision::changesBetween()}); here they are only queued, each as a
 * job made available at that moment ({@see AnnounceHardwareChanged}), and nothing about what is unlocked is
 * stored.
 *
 * The scheduler's job looks each minute at the minute after next, `[T+60s, T+120s)` from the start of the
 * minute it runs in, so windows do not overlap and each moment is queued once; a run more than a minute late
 * leaves a window, which the hardware's own read each minute covers. A change of a session inside that time is
 * announced at once ({@see UnlockAnnouncements}), and its moments up to `T+120s` queued by {@see queuePlaces()}.
 */
final readonly class UnlockMoments
{
    /** How far ahead of the start of its minute the clock's window starts, in seconds. */
    public const int WINDOW_FROM_SECONDS = 60;

    /** How far ahead of the start of its minute the clock's window ends, in seconds, not included. */
    public const int WINDOW_TO_SECONDS = 120;

    /**
     * @param  AccessDecision  $decision  The moments the answer changes.
     * @param  Dispatcher  $bus  Queues each moment.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private AccessDecision $decision,
        private Dispatcher $bus,
        private ClockInterface $clock,
    ) {}

    /**
     * Queue every moment of the clock's window for the minute this runs in.
     *
     * @return int How many moments were queued.
     */
    public function queueWindow(): int
    {
        $minute = $this->now()->startOfMinute();

        return $this->queue($minute->addSeconds(self::WINDOW_FROM_SECONDS), $minute->addSeconds(self::WINDOW_TO_SECONDS), null);
    }

    /**
     * Queue the moments at some places from now to the end of the clock's next window, after a change of an
     * session there.
     *
     * @param  list<int>  $areaKeys  The areas, by row key.
     * @param  list<int>  $toolKeys  The tools, by row key.
     * @return int How many moments were queued.
     */
    public function queuePlaces(array $areaKeys, array $toolKeys): int
    {
        $now = $this->now();

        return $this->queue($now, $now->startOfMinute()->addSeconds(self::WINDOW_TO_SECONDS), ['a' => $areaKeys, 't' => $toolKeys]);
    }

    /**
     * Queue the moments inside a window, at some places only where named.
     *
     * @param  CarbonImmutable  $from  The window's start, included.
     * @param  CarbonImmutable  $to  Its end, not included.
     * @param  ?array{a: list<int>, t: list<int>}  $only  The areas and tools to queue for; null for every place.
     * @return int How many moments were queued.
     */
    private function queue(CarbonImmutable $from, CarbonImmutable $to, ?array $only): int
    {
        $queued = 0;
        foreach ($this->decision->changesBetween($from->toDateTimeImmutable(), $to->toDateTimeImmutable(), $this->handUnlocksBetween($from, $to)) as [$placeKey, $atTool, $moment]) {
            if ($only !== null && ! in_array($placeKey, $only[$atTool ? 't' : 'a'], true)) {
                continue;
            }
            $this->bus->dispatch((new AnnounceHardwareChanged($placeKey, $atTool))->delay(CarbonImmutable::instance($moment)));
            $queued++;
        }

        return $queued;
    }

    /**
     * The admins' unlocks that end inside a window, each with the place of its piece, read in one statement.
     *
     * @param  CarbonImmutable  $from  The window's start, included.
     * @param  CarbonImmutable  $to  Its end, not included.
     * @return list<array{0: Tool|Area, 1: HandUnlock}>
     */
    private function handUnlocksBetween(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $found = [];
        $pieces = Hardware::query()->whereNull('retired_at')->where('unlock_ends_at', '>=', $from)->where('unlock_ends_at', '<', $to)->with(['tool', 'area'])->orderBy('id')->get();
        foreach ($pieces as $piece) {
            $place = $piece->tool_id !== null ? $piece->tool : ($piece->area_id !== null ? $piece->area : null);
            $hand = HandUnlock::of($piece, $from);
            if ($place !== null && $hand !== null) {
                $found[] = [$place, $hand];
            }
        }

        return $found;
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
