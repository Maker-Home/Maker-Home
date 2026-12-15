<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessUnlocks;
use App\Http\Resources\Reference;
use App\Support\Access\UnlockCandidate;
use App\Support\Api\Caller;

/**
 * The spans a door might be kept unlocked for, for a unit test of the decider: the spans the test gave,
 * kept as the events part keeps them, to the areas asked about, whose window opens no later than a day
 * after the moment and whose opening plus the time stored is after it; none unless the test gives some.
 * Each call is counted, with what it asked.
 */
final class ScriptedAccessUnlocks implements AccessUnlocks
{
    /** @var list<UnlockCandidate> The spans the test gave. */
    public array $spans = [];

    /** @var list<array{0: list<int>, 1: \DateTimeImmutable}> Each call's areas and moment, in order. */
    public array $asked = [];

    /**
     * The spans given at the areas asked about that the contract reads for the moment.
     *
     * @param  list<int>  $areaKeys  The areas, by row key.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<int>  $toolKeys  The tools, by row key.
     * @return list<UnlockCandidate>
     */
    #[\Override]
    public function listCandidatesAt(array $areaKeys, \DateTimeImmutable $at, array $toolKeys = []): array
    {
        $this->asked[] = [$areaKeys, $at];
        $horizon = $at->modify('+'.self::MERGE_HORIZON_SECONDS.' seconds');

        return array_values(array_filter($this->spans, static fn (UnlockCandidate $span): bool => in_array($span->placeKey, $span->atTool ? $toolKeys : $areaKeys, true)
            && $span->opensAt <= $horizon && $span->opensAt->modify('+'.$span->unlockSeconds.' seconds') > $at));
    }

    /**
     * The spans given that open or end inside a window, or hold its start.
     *
     * @param  \DateTimeImmutable  $from  The window's start, included.
     * @param  \DateTimeImmutable  $to  Its end, not included.
     * @return list<UnlockCandidate>
     */
    #[\Override]
    public function listCandidatesBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return array_values(array_filter($this->spans, static fn (UnlockCandidate $span): bool => $span->opensAt < $to->modify('+'.self::MERGE_HORIZON_SECONDS.' seconds')
            && $span->opensAt->modify('+'.$span->unlockSeconds.' seconds') > $from));
    }

    /**
     * No session is summed up in a unit test of the decider.
     *
     * @param  list<int>  $sessionKeys  The sessions, by row key.
     * @param  Caller  $caller  Who is asking.
     * @return array<int, Reference>
     */
    #[\Override]
    public function listSummaries(array $sessionKeys, Caller $caller): array
    {
        return [];
    }

    /**
     * Give a span: a session whose window opens at a moment, kept unlocked for so long.
     *
     * @param  int  $areaKey  The area's row key.
     * @param  int  $sessionKey  The session's row key.
     * @param  \DateTimeImmutable  $opensAt  When the window opens.
     * @param  int  $seconds  The time stored.
     * @param  bool  $published  Whether the session is published.
     * @param  bool  $private  Whether it is private.
     * @param  bool  $canceled  Whether it is canceled.
     * @param  bool  $atTool  Whether the place is a tool, the key a tool's.
     */
    public function give(int $areaKey, int $sessionKey, \DateTimeImmutable $opensAt, int $seconds, bool $published = true, bool $private = false, bool $canceled = false, bool $atTool = false): void
    {
        $this->spans[] = new UnlockCandidate($areaKey, $sessionKey, $published, $private, $canceled, $opensAt, $seconds, $atTool);
    }
}
