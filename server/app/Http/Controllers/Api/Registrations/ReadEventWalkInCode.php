<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\ReadEventWalkInCodeRequest;
use App\Http\Resources\Registrations\EventWalkInCode as EventWalkInCodeAnswer;
use App\Models\Registrations\EventWalkInCode;
use App\Services\Registrations\EventWalkInCodeAnswers;
use App\Services\Registrations\EventWalkInCodes;
use App\Support\Api\AddressFacts;
use App\Support\Refusal;

/**
 * Read an event walk-in code (docs/design.md EVT-40): the event it lets a person into, when it runs out and
 * where it stands. The page a person opens by scanning the code reads it first.
 *
 * Anyone may read it with the code's secret, in the query: its id alone is answered as a code that does not
 * exist, and a wrong secret is counted against the caller's address as a refused credential. It names
 * nobody.
 */
final readonly class ReadEventWalkInCode
{
    /**
     * @param  EventWalkInCodes  $codes  The secret's check.
     * @param  EventWalkInCodeAnswers  $answers  The answer.
     */
    public function __construct(
        private EventWalkInCodes $codes,
        private EventWalkInCodeAnswers $answers,
    ) {}

    /**
     * Read it.
     *
     * @param  ReadEventWalkInCodeRequest  $request  The secret.
     * @param  EventWalkInCode  $eventWalkInCodeId  The code the path names.
     * @return EventWalkInCodeAnswer|Refusal A refusal with code `notFound` for a wrong secret.
     */
    public function __invoke(ReadEventWalkInCodeRequest $request, EventWalkInCode $eventWalkInCodeId): EventWalkInCodeAnswer|Refusal
    {
        $proven = $this->codes->proven($eventWalkInCodeId, $request->secret(), AddressFacts::of($request)->callerAddress());

        return $proven instanceof Refusal ? $proven : $this->answers->one($eventWalkInCodeId);
    }
}
