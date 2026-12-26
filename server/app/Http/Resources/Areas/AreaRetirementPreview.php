<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Support\Contract\Derived;
use App\Support\Contract\Example;

/**
 * What retiring an area would move to the area that takes what uses it, read before it is retired
 * (ACC-29): whether an area to take it must be named, and each type of record that would
 * move, with how many and, by name, those the caller may read; which access has its door kept unlocked
 * turned off; and how many people the move of the published sessions is sent to. Nothing is written. A
 * retired area moves nothing.
 */
#[Example(['moveToNeeded' => true, 'notifiedSessions' => 2, 'notifiedPeople' => 9])]
final readonly class AreaRetirementPreview
{
    /**
     * @param  bool  $moveToNeeded  Whether retiring it asks for the area that takes what uses it: true where anything of any part but the age lines would move. Derived.
     * @param  RetirementPart  $areas  The areas directly inside it that are not retired, which move with everything inside them.
     * @param  RetirementPart  $tools  Its tools that are not retired.
     * @param  RetirementPart  $hardware  The hardware located at it that is not retired, which keeps its key.
     * @param  ComingSessionsPart  $comingSessions  The sessions held in it that are not canceled and have not ended, which are held in the area that takes it from then on, their times kept. Derived.
     * @param  RetirementPart  $sessionAccess  The sessions that are not canceled and have not ended whose access opens it, which open the area that takes it in its place. Derived.
     * @param  RetirementPart  $programAccess  The programs that are not retired whose access opens it, which open the area that takes it in its place.
     * @param  RetirementPart  $certifications  The certifications not retired that belong to it, which belong to the area that takes it.
     * @param  list<RetirementAgeLine>  $ageLines  Its own lines stricter than alone, each of which the area that takes it is given where its own line for the band is less strict; empty where none is.
     * @param  RetirementPart  $sessionUnlocksTurnedOff  The sessions of `sessionAccess` whose access keeps this area's door unlocked by itself, which is turned off as their access moves and is not carried to the area that takes it; an admin or an instructor turns it on again by an edit. Derived.
     * @param  RetirementPart  $programUnlocksTurnedOff  The programs of `programAccess` whose access keeps this area's door unlocked by itself, which is turned off as their access moves, as for a session.
     * @param  int  $notifiedSessions  How many of `comingSessions` are published, so that the people registered for them are sent a notice of the move and may cancel for a full refund as a move by hand allows. Derived.
     * @param  int  $notifiedPeople  How many people hold a registration that is not canceled for those sessions, each sent that notice. Derived.
     */
    public function __construct(
        #[Derived] public bool $moveToNeeded,
        public RetirementPart $areas,
        public RetirementPart $tools,
        public RetirementPart $hardware,
        #[Derived] public ComingSessionsPart $comingSessions,
        #[Derived] public RetirementPart $sessionAccess,
        public RetirementPart $programAccess,
        public RetirementPart $certifications,
        public array $ageLines,
        #[Derived] public RetirementPart $sessionUnlocksTurnedOff,
        public RetirementPart $programUnlocksTurnedOff,
        #[Derived] public int $notifiedSessions,
        #[Derived] public int $notifiedPeople,
    ) {}
}
