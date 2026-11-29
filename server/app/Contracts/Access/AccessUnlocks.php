<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Http\Resources\Events\EventSummary;
use App\Services\Access\AccessDecision;
use App\Support\Access\UnlockCandidate;
use App\Support\Api\Caller;

/**
 * What the access part reads of events for a door or a tool kept unlocked by itself (docs/design.md EVT-39,
 * HW-7, P5): the spans that might hold a moment, those that might begin or end inside a window, and the events an access record's unlock entries name. The events part
 * implements it. It answers facts as they stand and decides nothing: whether a door is unlocked, and until
 * when, is {@see AccessDecision}'s alone. It writes nothing.
 */
interface AccessUnlocks
{
    /** How far after a moment a span may open and still be read, so that spans that meet run as one: a day. */
    public const int MERGE_HORIZON_SECONDS = 86400;

    /**
     * Every candidate span at some areas and tools for a moment, in one statement: each meeting of an event,
     * whatever its state, whose access names one of the places with a set time, whose window opens no later
     * than {@see MERGE_HORIZON_SECONDS} after the moment, and whose opening plus the time stored is after it.
     *
     * @param  list<int>  $areaKeys  The areas, by row key.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<int>  $toolKeys  The tools, by row key.
     * @return list<UnlockCandidate> The areas' first, then the tools', each in the order of the places' row keys, then the windows' openings, then the events' row keys.
     */
    public function candidatesAt(array $areaKeys, \DateTimeImmutable $at, array $toolKeys = []): array;

    /**
     * Every candidate span at any area or tool that might begin, end or join another inside a window: each
     * meeting of an event, whatever its state, whose access names a place with a set time, whose window
     * opens before the window's end and {@see MERGE_HORIZON_SECONDS} after it, and whose opening plus the
     * time stored is after the window's start.
     *
     * @param  \DateTimeImmutable  $from  The window's start, included.
     * @param  \DateTimeImmutable  $to  Its end, not included.
     * @return list<UnlockCandidate>
     */
    public function candidatesBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): array;

    /**
     * The summary of each of some events that the caller may read as the read of an event decides it, in a
     * fixed number of statements: a draft or a private event only to a caller who reads every event.
     *
     * @param  list<int>  $eventKeys  The events, by row key.
     * @param  Caller  $caller  Who is asking.
     * @return array<int, EventSummary> By the event's row key; one the caller may not read, or not on file, is left out.
     */
    public function summariesFor(array $eventKeys, Caller $caller): array;
}
