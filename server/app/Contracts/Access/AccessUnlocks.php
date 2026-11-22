<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Http\Resources\Events\EventSummary;
use App\Services\Access\AccessDecision;
use App\Support\Access\UnlockCandidate;
use App\Support\Api\Caller;

/**
 * What the access part reads of events for a door kept unlocked by itself (docs/design.md EVT-39, P5): the
 * spans that might hold a moment, and the events an access record's unlock entries name. The events part
 * implements it. It answers facts as they stand and decides nothing: whether a door is unlocked, and until
 * when, is {@see AccessDecision}'s alone. It writes nothing.
 */
interface AccessUnlocks
{
    /** How far after a moment a span may open and still be read, so that spans that meet run as one: a day. */
    public const int MERGE_HORIZON_SECONDS = 86400;

    /**
     * Every candidate span at some areas for a moment, in one statement: each meeting of an event, whatever
     * its state, whose access names one of the areas with a set time, whose window opens no later than
     * {@see MERGE_HORIZON_SECONDS} after the moment, and whose opening plus the time stored is after it.
     *
     * @param  list<int>  $areaKeys  The areas, by row key.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<UnlockCandidate> In the order of the areas' row keys, then the windows' openings, then the events' row keys.
     */
    public function candidatesAt(array $areaKeys, \DateTimeImmutable $at): array;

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
