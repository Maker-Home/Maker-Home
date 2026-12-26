<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionRequests;

use App\Enums\SessionRequests\SessionRequestState;
use App\Enums\SessionRequests\TimeOfDay;
use App\Enums\SessionRequests\Weekday;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A session request, as the API gives it (EVT-17): who asked, for which program or what
 * session suggested, the days and times that suit them, where it stands, the session whose publishing ended
 * it, when it was made and ended, and how many messages its thread holds. Its status is worked out from how
 * it ended.
 */
#[Example(['id' => 'Bs5kD8tL', 'weekdays' => ['saturday', 'sunday'], 'timesOfDay' => ['afternoon'], 'state' => 'open', 'createdAt' => '2030-01-15T14:05:00Z', 'endedAt' => null, 'messageCount' => 0])]
final readonly class SessionRequest
{
    /**
     * @param  PublicId  $id  The request's id.
     * @param  ?Reference  $person  Who asked; left out to a caller not signed in.
     * @param  ?Reference  $program  The program asked for; null for a suggestion not put under a program.
     * @param  ?ProgramSuggestion  $suggestion  The program suggested, as the person typed it; null for an ask for a program.
     * @param  list<Weekday>  $weekdays  The days that suit, in the order of the week; empty for any.
     * @param  list<TimeOfDay>  $timesOfDay  The times that suit, in the order of the day; empty for any.
     * @param  SessionRequestState  $state  Open, or how it ended.
     * @param  ?SessionSummary  $session  The session whose publishing ended it; null for any other.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $endedAt  When it ended; null while it is open.
     * @param  int  $messageCount  How many messages its thread holds, which the stewards of the area a suggestion names write to its person (EVT-17, EVT-46); 0 for none, and for a request that names no area, which has no thread.
     */
    public function __construct(
        public PublicId $id,
        #[MayBeLeftOut] #[References('person')] public ?Reference $person,
        #[References('program')] public ?Reference $program,
        public ?ProgramSuggestion $suggestion,
        public array $weekdays,
        public array $timesOfDay,
        public SessionRequestState $state,
        public ?SessionSummary $session,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $endedAt,
        #[Derived] public int $messageCount = 0,
    ) {}
}
